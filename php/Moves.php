<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Backup;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;
use stdClass;

/** Finds a node and ports for one server after the other, and remembers what it gave away. */
final class Moves
{
    /** @var array<int, Room> */
    private array $rooms;

    /** @var array<int, array<string, mixed>> */
    private array $nodes = [];

    /** @var array<int, list<stdClass>> */
    private array $ports = [];

    /** @var Collection<int, int> */
    private Collection $backups;

    /** @var Collection<int, Collection<int, int>> */
    private Collection $mounts;

    /** @var array<int, array<int, mixed>> */
    private array $offered = [];

    /** @var array<int, array<int, bool>> server: nodes to which its last move did not work */
    private array $broke = [];

    /** @var Collection<int, Egg> */
    private Collection $eggs;

    /**
     * @param  array<int, stdClass>  $rows
     * @param  array<string, mixed>  $input
     * @param  array<int, mixed>  $known
     */
    public function __construct(array $rows, private readonly array $input, private readonly array $known)
    {
        $this->rooms = Room::of($input['to']);
        $this->eggs = Egg::query()->with('tags')->whereKey(array_unique(array_column($rows, 'egg_id')))->get()->keyBy('id');
        $this->backups = $this->mounts = collect();
        foreach (array_chunk(array_keys($rows), 1000) as $ids) {
            foreach (DB::table('allocations')->whereIn('server_id', $ids)->orderBy('id')->get(['id', 'server_id', 'ip', 'ip_alias', 'port']) as $one) {
                $this->ports[$one->server_id][] = $one;
            }
            // Backups on the node itself stay behind: the transfer takes the files only.
            $this->backups = $this->backups->union(DB::table('backups')->whereIn('server_id', $ids)->whereNull('deleted_at')->where('is_successful', true)->where('disk', Backup::ADAPTER_WINGS)
                ->selectRaw('server_id, count(*) as count')->groupBy('server_id')->pluck('count', 'server_id'));
            $this->mounts = $this->mounts->union(DB::table('mount_server')->whereIn('server_id', $ids)->get()->groupBy('server_id')->map->pluck('mount_id'));
            // What a broken move had copied by then can still lie on that node, and the next one puts its files beside it.
            foreach (DB::table('server_transfers')->whereIn('server_id', $ids)->whereIn('new_node', $input['to'])->whereNotNull('successful')->orderBy('id')->get(['server_id', 'new_node', 'successful']) as $one) {
                $this->broke[$one->server_id][$one->new_node] = ! $one->successful;
            }
        }
        foreach ($this->rooms as $id => $room) {
            $this->offered[$id] = DB::table('mount_node')->where('node_id', $id)->pluck('mount_id')->all();
        }
        foreach (Node::query()->whereKey([...array_column($rows, 'node_id'), ...$input['to']])->get() as $node) {
            $room = $this->rooms[$node->id] ?? null;
            $used = $room ? ['memory' => $room->memory, 'disk' => $room->disk] : $node->allocatedResources();
            $this->nodes[$node->id] = [
                'id' => $node->id, 'name' => $node->name, 'out' => 0, 'in' => 0, 'memory' => [$used['memory'], $used['memory']], 'disk' => [$used['disk'], $used['disk']],
                'most' => [(int) ($node->memory * (1 + $node->memory_overallocate / 100)), (int) ($node->disk * (1 + $node->disk_overallocate / 100))],
            ];
        }
    }

    /** @param array<int, mixed>|null $state @return array<string, mixed> */
    public function plan(stdClass $row, ?array $state, bool $can): array
    {
        $old = $this->ports[$row->id] ?? [];
        usort($old, fn (stdClass $a, stdClass $b): int => ($b->id === $row->allocation_id) <=> ($a->id === $row->allocation_id) ?: $a->id <=> $b->id);
        $main = $old[0] ?? null;
        $before = ['node' => $row->node, 'address' => $main ? ($main->ip_alias ?: $main->ip).':'.$main->port : null, 'ports' => count($old)];
        if (! $can) {
            return ['before' => $before];
        }
        $no = null;
        $best = null;
        foreach ($this->rooms as $id => $room) {
            // The reason that comes closest to working is the one people hear.
            $say = function (int $rank, string $reason, array $facts = []) use (&$no, $room): void {
                if ($no === null || $rank > $no[0]) {
                    $no = [$rank, $reason, ['node' => $room->node->name, ...$facts]];
                }
            };
            if ($id === $row->node_id) {
                $say(0, 'same_node');
            } elseif ($room->node->maintenance_mode) {
                $say(1, 'target_maintenance');
            } elseif (! isset($this->known[$id])) {
                $say(2, 'target_away');
            } elseif (! $this->input['ignore_tags'] && ! $room->accepts($this->eggs[$row->egg_id])) {
                $say(3, 'not_accepted');
            } elseif (! $room->fits($row->memory, $row->disk)) {
                $say(4, 'no_room', ['memory' => $row->memory, 'disk' => $row->disk, 'free_memory' => (int) max(0, $room->mostMemory - $room->memory), 'free_disk' => (int) max(0, $room->mostDisk - $room->disk)]);
            } elseif (! $ports = $room->ports($old === [] ? [0] : array_column($old, 'port'), $this->input['same_ports'])) {
                $say(5, $this->input['same_ports'] ? 'no_same_port' : 'no_port', ['ports' => max(1, count($old))]);
            } elseif ($best === null || $room->load($row->memory, $row->disk) < $best[0]) {
                $best = [$room->load($row->memory, $row->disk), $id, $ports];
            }
        }
        if ($best === null) {
            return ['before' => $before, 'reason' => $no[1], 'facts' => $no[2]];
        }
        [, $to, $ports] = $best;
        $this->rooms[$to]->take($row->memory, $row->disk, $ports['places']);
        foreach ([[$row->node_id, 'out', -1], [$to, 'in', 1]] as [$id, $way, $sign]) {
            $this->nodes[$id][$way]++;
            $this->nodes[$id]['memory'][1] += $sign * $row->memory;
            $this->nodes[$id]['disk'][1] += $sign * $row->disk;
        }
        $runs = in_array($state[0] ?? null, ['running', 'starting'], true);

        return [
            'to' => $to, 'before' => $before,
            'after' => ['node' => $this->rooms[$to]->node->name, 'address' => $ports['address'], 'allocation' => $ports['ids'][0], 'more' => array_slice($ports['ids'], 1)],
            'notes' => array_filter([
                'stops' => $runs ? 1 : 0, 'ports' => $ports['changed'], 'backups' => (int) ($this->backups[$row->id] ?? 0),
                'mounts' => count(array_diff(($this->mounts[$row->id] ?? collect())->all(), $this->offered[$to])),
                'leftover' => (int) ($this->broke[$row->id][$to] ?? false),
                'no_limit' => $row->memory === 0 || $row->disk === 0 ? 1 : 0,
            ]),
        ];
    }

    /** @return array<int, array<string, mixed>> only nodes that take part */
    public function nodes(): array
    {
        return array_filter($this->nodes, fn (array $one): bool => $one['in'] + $one['out'] > 0 || isset($this->rooms[$one['id']]));
    }
}
