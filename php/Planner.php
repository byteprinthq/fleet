<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Pterodactyl\Models\User;
use stdClass;

/** Looks at every chosen server and writes down what would change, what cannot be done and why. Nothing happens to a server here. */
final class Planner
{
    /** What each limit is called in the panel, and the most that is taken for it. */
    public const array LIMITS = ['memory' => ['memory', 100_000_000], 'cpu' => ['cpu', 1_000_000], 'disk' => ['disk', 1_000_000_000], 'backups' => ['backup_limit', 100_000]];

    /** @var array<string, int> */
    private array $reasons = [];

    /** @var array<string, int> */
    private array $notes = [];

    /** @var array<string, array{0: int, 1: int}> */
    private array $sizes = [];

    /** @var array<int, array<string, mixed>> */
    private array $nodes = [];

    private int $can = 0;

    private ?Moves $move = null;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public static function input(string $kind, array $input): array
    {
        $size = fn (string $what, int $most): array => [
            $what => ['sometimes', 'nullable', 'array:way,value'],
            "$what.way" => ["required_with:$what", Rule::in(['to', 'by'])],
            "$what.value" => ["required_with:$what", 'integer:strict', "between:-$most,$most"],
        ];
        $clean = Validator::make($input, match ($kind) {
            'move' => [
                'to' => ['required', 'array', 'min:1', 'max:200'], 'to.*' => ['integer', 'distinct', 'exists:nodes,id'],
                'same_ports' => ['required', 'boolean'], 'start_again' => ['required', 'boolean'], 'ignore_tags' => ['required', 'boolean'],
            ],
            'limits' => array_merge(...array_map(fn (string $what, array $one): array => $size($what, $one[1]), array_keys(self::LIMITS), self::LIMITS)),
            'owner' => ['user_id' => ['required', 'integer', 'exists:users,id']],
            // One line, as it is typed into a console.
            'command' => ['command' => ['required', 'string', 'max:1000', 'not_regex:/[\x00-\x1F\x7F]/']],
            default => [],
        })->validate();
        if ($kind === 'limits') {
            $clean = array_filter($clean, fn (mixed $one): bool => is_array($one) && ! ($one['way'] === 'by' && $one['value'] === 0));
            throw_if($clean === [], Refused::class, 'no_limits');
            throw_if(array_any($clean, fn (array $one): bool => $one['way'] === 'to' && $one['value'] < 0), Refused::class, 'negative');
        }
        if ($kind === 'owner') {
            $clean['name'] = User::query()->findOrFail($clean['user_id'])->username;
        }
        if ($kind === 'move') {
            $clean['to'] = array_map(intval(...), $clean['to']);
            $clean['names'] = DB::table('nodes')->whereIn('id', $clean['to'])->orderBy('name')->pluck('name')->all();
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $ids
     * @param  Run|null  $undo  take this one back
     */
    public static function make(User $user, string $kind, array $input, array $ids, ?Run $undo = null, ?Run $again = null): Run
    {
        // Plans that nobody began.
        Run::query()->where('status', 'draft')->where('created_at', '<', now()->subDay())->delete();
        $self = new self;
        $steps = $self->steps($kind, $input, $ids, $undo);
        throw_if($steps === [], Refused::class, 'nobody');

        return DB::transaction(function () use ($self, $user, $kind, $input, $undo, $again, $steps): Run {
            $run = Run::query()->create([
                'user_id' => $user->id, 'user_name' => $user->username, 'actor_id' => $user->id, 'actor_name' => $user->username, 'kind' => $kind, 'input' => $input,
                'undo_of' => $undo?->id, 'again_of' => $again?->id, 'per_node' => $kind === 'move' ? 1 : 3,
                'sums' => ['count' => count($steps), 'can' => $self->can, 'reasons' => $self->reasons, 'notes' => $self->notes, 'sizes' => $self->sizes, 'nodes' => array_values($self->nodes)],
            ]);
            foreach (array_chunk($steps, 500) as $some) {
                DB::table('fleetx_steps')->insert(array_map(fn (array $one): array => ['run_id' => $run->id, ...$one], $some));
            }

            return $run;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function steps(string $kind, array $input, array $ids, ?Run $undo): array
    {
        $rows = [];
        $busy = [];
        foreach (array_chunk($ids, 1000) as $some) {
            $rows += DB::table('servers')->join('nodes', 'nodes.id', '=', 'servers.node_id')->join('users', 'users.id', '=', 'servers.owner_id')->whereIn('servers.id', $some)
                ->select(['servers.id', 'servers.uuid', 'servers.name', 'servers.node_id', 'servers.status', 'servers.skip_scripts', 'servers.egg_id', 'servers.memory', 'servers.cpu', 'servers.disk', 'servers.backup_limit',
                    'servers.owner_id', 'servers.allocation_id', 'users.username as owner', 'nodes.name as node', 'nodes.maintenance_mode'])
                ->selectRaw('exists(select 1 from server_transfers where server_transfers.server_id = servers.id and server_transfers.successful is null) as moving')
                ->get()->keyBy('id')->all();
            $busy += self::busy($some);
        }
        // In the order in which they were chosen.
        $rows = array_filter(array_replace(array_fill_keys($ids, null), $rows));
        $known = $kind === 'owner' ? [] : States::of(array_values(array_unique([...array_column($rows, 'node_id'), ...($input['to'] ?? [])])), fresh: true);
        $live = fn (stdClass $row): ?array => isset($known[$row->node_id]) ? $known[$row->node_id][$row->uuid] ?? ['offline', 0, 0, 0] : null;

        $weigh = fn (stdClass $row): int => ($live($row)[3] ?? 0) ?: $row->disk * 1048576;
        if ($kind === 'move') {
            // The small ones first: most of them are through before a large one can go wrong.
            uasort($rows, fn (stdClass $a, stdClass $b): int => $weigh($a) <=> $weigh($b) ?: $a->id <=> $b->id);
            $this->move = new Moves($rows, $input, $known);
        }
        $rooms = $kind === 'limits' ? Room::of(array_values(array_unique(array_column($rows, 'node_id')))) : [];
        foreach ($rooms as $id => $room) {
            $this->nodes[$id] = ['id' => $id, 'name' => $room->node->name, 'servers' => 0, 'memory' => [$room->memory, $room->memory], 'disk' => [$room->disk, $room->disk], 'most' => [(int) $room->mostMemory, (int) $room->mostDisk]];
        }
        $shops = $kind === 'delete' ? Ends::shops(array_keys($rows)) : [];
        $back = $undo ? $undo->steps()->where('status', 'done')->whereNotNull('after')->get()->keyBy('server_id')->all() : null;

        $steps = [];
        $n = 0;
        foreach ($rows as $row) {
            $state = $live($row);
            $one = ['server_id' => $row->id, 'uuid' => $row->uuid, 'name' => $row->name, 'node_id' => $row->node_id, 'to_node_id' => null, 'weight' => ++$n, 'status' => 'waiting', 'reason' => null, 'facts' => null, 'before' => null, 'after' => null, 'notes' => []];
            $facts = null;
            if (isset($busy[$row->id])) {
                $reason = 'in_run';
                $facts = $busy[$row->id];
            } elseif (isset($shops[$row->id])) {
                // Sold by Shop: it goes the way Shop's servers go.
                $reason = 'shop';
            } else {
                $reason = Check::state($kind, $row->status, (bool) $row->moving, (bool) $row->maintenance_mode, (bool) $row->skip_scripts, $state[0] ?? null);
            }
            $goal = match ($kind) {
                'limits' => $this->limits($row, $input, $back === null ? null : $back[$row->id] ?? false, $state),
                // Whoever owns it now: if that changes before it is deleted, it is not the server that was meant.
                'delete' => ['before' => ['id' => $row->owner_id, 'name' => $row->owner]],
                'owner' => $this->owner($row, $input, $back === null ? null : $back[$row->id] ?? false),
                'move' => $this->move->plan($row, $state, $reason === null),
                default => [],
            };
            $one['before'] = $goal['before'] ?? null;
            $one['after'] = $goal['after'] ?? null;
            $one['to_node_id'] = $goal['to'] ?? null;
            if ($reason === null && isset($goal['reason'])) {
                $reason = $goal['reason'];
                $facts = $goal['facts'] ?? null;
            }
            if ($reason !== null) {
                [$one['status'], $one['reason'], $one['facts'], $one['notes']] = ['blocked', $reason, $facts, null];
                $this->reasons[$reason] = ($this->reasons[$reason] ?? 0) + 1;
            } else {
                $this->can++;
                $one['notes'] = $goal['notes'] ?? [];
                if ($kind === 'limits') {
                    $this->count($row, $one, $rooms[$row->node_id] ?? null);
                }
                foreach (array_keys($one['notes']) as $note) {
                    $this->notes[$note] = ($this->notes[$note] ?? 0) + 1;
                }
            }
            foreach (['facts', 'before', 'after', 'notes'] as $key) {
                $one[$key] = $one[$key] === null || $one[$key] === [] ? null : json_encode($one[$key], JSON_THROW_ON_ERROR);
            }
            $steps[] = $one;
        }
        if ($kind === 'move') {
            $this->nodes = $this->move->nodes();
        }
        arsort($this->reasons);

        return $steps;
    }

    /** Servers that another piece of work has in hand. @param list<int> $ids @return array<int, array{run: int, by: string}> */
    public static function busy(array $ids, ?int $except = null): array
    {
        return DB::table('fleetx_steps')->join('fleetx_runs', 'fleetx_runs.id', '=', 'fleetx_steps.run_id')->whereIn('fleetx_steps.server_id', $ids)->whereIn('fleetx_steps.status', ['waiting', 'running'])
            ->whereIn('fleetx_runs.status', Run::ACTIVE)->when($except, fn ($query) => $query->where('fleetx_runs.id', '!=', $except))
            ->get(['fleetx_steps.server_id', 'fleetx_runs.id', 'fleetx_runs.actor_name'])->mapWithKeys(fn ($one): array => [$one->server_id => ['run' => $one->id, 'by' => $one->actor_name]])->all();
    }

    /** @param array<string, mixed> $input @param Step|false|null $back @param array<int, mixed>|null $state @return array<string, mixed> */
    private function limits(stdClass $row, array $input, Step|false|null $back, ?array $state): array
    {
        if ($back === false) {
            return ['reason' => 'gone'];
        }
        $before = $after = $notes = [];
        $reason = null;
        foreach (self::LIMITS as $what => [$column, $most]) {
            $now = (int) $row->{$column};
            if ($back) {
                if (! array_key_exists($what, $back->after ?? [])) {
                    continue;
                }
                if ($back->after[$what] !== $now) {
                    $reason = 'changed';
                }
                $new = $back->before[$what];
            } elseif (isset($input[$what])) {
                ['way' => $way, 'value' => $value] = $input[$what];
                if ($way === 'by' && $now === 0 && $what !== 'backups') {
                    // More or less than unlimited is nothing anybody could mean.
                    [$before[$what], $after[$what], $reason] = [0, 0, 'unlimited'];

                    continue;
                }
                $new = $way === 'to' ? $value : $now + $value;
                // 0 means "without a limit": nobody gets there by taking away.
                if ($way === 'by' && ($new < 0 || ($new === 0 && $what !== 'backups'))) {
                    $reason = 'too_small';
                } elseif ($new > $most) {
                    $reason = 'too_large';
                }
            } else {
                continue;
            }
            [$before[$what], $after[$what]] = [$now, $new];
        }
        $reason ??= $before === $after ? 'same' : null;
        if (($after['disk'] ?? 0) > 0 && ($state[3] ?? 0) > $after['disk'] * 1048576) {
            $notes['disk_full'] = (int) round($state[3] / 1048576);
        }
        if (($after['memory'] ?? 0) > 0 && ($state[1] ?? 0) > $after['memory'] * 1048576) {
            $notes['memory_full'] = (int) round($state[1] / 1048576);
        }
        if (array_any(['memory', 'cpu', 'disk'], fn (string $what): bool => ($after[$what] ?? 1) === 0 && $before[$what] !== 0)) {
            $notes['no_limit'] = 1;
        }

        return ['before' => $before, 'after' => $after, 'reason' => $reason, 'notes' => $notes];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function owner(stdClass $row, array $input, Step|false|null $back): array
    {
        if ($back === false) {
            return ['reason' => 'gone'];
        }
        $before = ['id' => $row->owner_id, 'name' => $row->owner];
        $after = $back ? $back->before : ['id' => $input['user_id'], 'name' => $input['name']];

        return ['before' => $before, 'after' => $after, 'reason' => match (true) {
            $back && $back->after['id'] !== $row->owner_id => 'changed',
            $back && ! User::query()->whereKey($after['id'])->exists() => 'owner_gone',
            $after['id'] === $row->owner_id => 'same',
            default => null,
        }];
    }

    /** @param array<string, mixed> $one */
    private function count(stdClass $row, array &$one, ?Room $room): void
    {
        foreach ($one['after'] as $what => $new) {
            $this->sizes[$what] ??= [0, 0];
            $this->sizes[$what][0] += $one['before'][$what];
            $this->sizes[$what][1] += $new;
        }
        if (! $room) {
            return;
        }
        $more = ['memory' => ($one['after']['memory'] ?? 0) - ($one['before']['memory'] ?? 0), 'disk' => ($one['after']['disk'] ?? 0) - ($one['before']['disk'] ?? 0)];
        $node = &$this->nodes[$row->node_id];
        $node['servers']++;
        $node['memory'][1] += $more['memory'];
        $node['disk'][1] += $more['disk'];
        if (($more['memory'] > 0 && $node['memory'][1] > $room->mostMemory) || ($more['disk'] > 0 && $node['disk'][1] > $room->mostDisk)) {
            $one['notes']['over_node'] = 1;
        }
    }
}
