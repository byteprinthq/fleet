<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use stdClass;

/** Which servers, in which order. The same for looking at the list and for "all that match". */
final readonly class Filter
{
    public const array STATES = ['running', 'starting', 'stopping', 'offline', 'unknown', 'suspended', 'installing', 'failed', 'restoring', 'moving'];

    public const array SORTS = ['name', 'node', 'game', 'owner', 'created', 'memory', 'cpu', 'disk', 'memory_use', 'cpu_use', 'disk_use'];

    public const array GROUPS = ['node', 'game', 'owner', 'label'];

    private const array LIVE = ['running', 'starting', 'stopping', 'offline', 'unknown'];

    /** A plan for so many fits into the memory that PHP gives a page. */
    public const int MOST = 10_000;

    /** @param array<string, mixed> $asked */
    private function __construct(private array $asked) {}

    /** @param array<string, mixed> $input */
    public static function from(array $input): self
    {
        return new self(Validator::make($input, self::rules())->validate());
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:200'],
            ...array_merge(...array_map(fn (string $key): array => [$key => ['nullable', 'array', 'max:200'], "$key.*" => ['integer', 'min:0']], ['node', 'game', 'label'])),
            'owner' => ['nullable', 'integer', 'min:1'],
            'state' => ['nullable', 'array', 'max:20'],
            'state.*' => [Rule::in(self::STATES)],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'down' => ['nullable', 'boolean'],
            'group' => ['nullable', Rule::in(self::GROUPS)],
        ];
    }

    /**
     * What somebody chose: single servers, or everything that matches without some.
     *
     * @return list<int>
     */
    public static function chosen(Request $request): array
    {
        $asked = $request->validate([
            'ids' => ['required_without:filter', 'array', 'max:'.self::MOST],
            'ids.*' => ['integer', 'min:1'],
            'filter' => ['required_without:ids', 'array'],
            'except' => ['sometimes', 'array', 'max:'.self::MOST],
            'except.*' => ['integer', 'min:1'],
        ]);
        $ids = isset($asked['ids']) ? array_map(intval(...), $asked['ids']) : array_diff(array_column(self::from($request->input('filter'))->rows(), 'id'), array_map(intval(...), $asked['except'] ?? []));
        $ids = array_values(array_unique($ids));
        throw_if($ids === [], Refused::class, 'nobody');
        throw_if(count($ids) > self::MOST, Refused::class, 'too_many', ['most' => self::MOST]);

        return $ids;
    }

    /** Every server that matches, with little about each. 5,000 of them are one question. @return list<stdClass> */
    public function rows(): array
    {
        $sort = $this->asked['sort'] ?? 'name';
        $down = (bool) ($this->asked['down'] ?? false);
        $way = $down ? 'desc' : 'asc';
        $size = fn (string $what): string => "case when servers.$what = 0 then 4294967296 else servers.$what end";
        $query = $this->query();
        $group = $this->asked['group'] ?? null;
        if ($group === 'label') {
            $query->selectRaw('(select concat(fleetx_labels.name, 0x1f, fleetx_labels.id) from fleetx_labelled join fleetx_labels on fleetx_labels.id = fleetx_labelled.label_id where fleetx_labelled.server_id = servers.id order by fleetx_labels.name limit 1) as grouped')->orderByRaw('grouped is null, grouped');
        } elseif ($group !== null) {
            [$id, $name] = ['node' => ['nodes.id', 'nodes.name'], 'game' => ['eggs.id', 'eggs.name'], 'owner' => ['users.id', 'users.username']][$group];
            $query->selectRaw("concat($name, 0x1f, $id) as grouped")->orderBy($name)->orderBy($id);
        }
        match ($sort) {
            'node' => $query->orderBy('nodes.name', $way),
            'game' => $query->orderBy('eggs.name', $way),
            'owner' => $query->orderBy('users.username', $way),
            'created' => $query->orderBy('servers.created_at', $way),
            'memory', 'cpu', 'disk' => $query->orderByRaw($size($sort)." $way"),
            default => null,
        };
        $rows = $query->orderBy('servers.name', $sort === 'name' ? $way : 'asc')->orderBy('servers.id')->get()->all();

        $states = $this->asked['state'] ?? [];
        $use = ['memory_use' => 1, 'cpu_use' => 2, 'disk_use' => 3][$sort] ?? null;
        $live = array_intersect($states, self::LIVE) !== [];
        $known = $live || $use !== null ? States::of(array_values(array_unique(array_column($rows, 'node_id')))) : [];
        if ($states !== []) {
            $rows = array_values(array_filter($rows, fn (stdClass $row): bool => in_array(States::word($row->status, (bool) $row->moving, self::live($known, $row)[0] ?? null), $states, true)));
        }
        if ($use !== null) {
            $order = array_flip(array_values(array_unique(array_map(fn (stdClass $row): string => $row->grouped ?? '', $rows))));
            $value = fn (stdClass $row): int|float => self::live($known, $row)[$use] ?? -1;
            // What nobody knows stands last, whichever way round.
            usort($rows, fn (stdClass $a, stdClass $b): int => ($order[$a->grouped ?? ''] <=> $order[$b->grouped ?? '']) ?: (($value($a) < 0) <=> ($value($b) < 0)) ?: ($down ? $value($b) <=> $value($a) : $value($a) <=> $value($b)));
        }

        return $rows;
    }

    public function grouped(): bool
    {
        return isset($this->asked['group']);
    }

    /** @param array<int, array<string, array<int, mixed>>|null> $known @return array<int, mixed>|null */
    private static function live(array $known, stdClass $row): ?array
    {
        // A node that answers without naming the server does not have it: it is off.
        return isset($known[$row->node_id]) ? $known[$row->node_id][$row->uuid] ?? ['offline', 0, 0, 0] : null;
    }

    private function query(): Builder
    {
        $query = DB::table('servers')->join('users', 'users.id', '=', 'servers.owner_id')->join('nodes', 'nodes.id', '=', 'servers.node_id')->join('eggs', 'eggs.id', '=', 'servers.egg_id')
            ->select(['servers.id', 'servers.uuid', 'servers.node_id', 'servers.status', 'servers.memory', 'servers.disk', 'servers.cpu'])
            ->selectRaw('exists(select 1 from server_transfers where server_transfers.server_id = servers.id and server_transfers.successful is null) as moving');
        foreach (['node' => 'servers.node_id', 'game' => 'servers.egg_id'] as $key => $column) {
            if (($this->asked[$key] ?? []) !== []) {
                $query->whereIn($column, $this->asked[$key]);
            }
        }
        if (isset($this->asked['owner'])) {
            $query->where('servers.owner_id', $this->asked['owner']);
        }
        if (($labels = $this->asked['label'] ?? []) !== []) {
            // 0 stands for "without a label".
            $query->where(fn (Builder $query) => $query->whereIn('servers.id', DB::table('fleetx_labelled')->select('server_id')->whereIn('label_id', $labels))
                ->when(in_array(0, array_map(intval(...), $labels), true), fn (Builder $query) => $query->orWhereNotIn('servers.id', DB::table('fleetx_labelled')->select('server_id'))));
        }
        // Every word has to be found somewhere.
        foreach (array_slice(preg_split('/\s+/u', trim((string) ($this->asked['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8) as $word) {
            $like = addcslashes($word, '\\%_');
            $query->where(function (Builder $query) use ($word, $like): void {
                foreach (['servers.name', 'servers.external_id', 'users.username', 'users.email', 'nodes.name', 'eggs.name'] as $column) {
                    $query->orWhere($column, 'like', "%$like%");
                }
                $query->orWhere('servers.uuid', 'like', "$like%");
                if (preg_match('/^\d{1,9}$/D', $word)) {
                    $query->orWhere('servers.id', (int) $word)->orWhereIn('servers.id', DB::table('allocations')->select('server_id')->whereNotNull('server_id')->where('port', (int) $word));
                } elseif (preg_match('/[.:]/', $word)) {
                    $query->orWhereIn('servers.id', DB::table('allocations')->select('server_id')->whereNotNull('server_id')
                        ->where(fn (Builder $query) => $query->whereRaw("concat(ip, ':', port) like ?", ["$like%"])->orWhereRaw("concat(ip_alias, ':', port) like ?", ["$like%"])));
                }
            });
        }

        return $query;
    }
}
