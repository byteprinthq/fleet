<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Node;

/**
 * What still fits on a node. The panel counts the servers that stand there. Here those on their way count as well, and those that a plan
 * in work will send, so that two moves never count on the same room or the same port.
 */
final class Room
{
    /** @var array<string, array<int, int>> address: port: number of the allocation */
    private array $free = [];

    /** @var array<int, bool> */
    private array $eggs = [];

    public int $memory = 0;

    public int $disk = 0;

    public readonly float $mostMemory;

    public readonly float $mostDisk;

    /** @var array<string, string> */
    private array $alias = [];

    private function __construct(public readonly Node $node)
    {
        // The same sum as in the panel's Node::isViable().
        $this->mostMemory = $node->memory * (1 + $node->memory_overallocate / 100);
        $this->mostDisk = $node->disk * (1 + $node->disk_overallocate / 100);
        ['memory' => $this->memory, 'disk' => $this->disk] = $node->allocatedResources();
    }

    /**
     * @param  list<int>  $ids
     * @param  Step|null  $for  the step that is about to move: only what is really on its way counts then, not what is still waiting
     * @return array<int, self>
     */
    public static function of(array $ids, ?Step $for = null): array
    {
        $rooms = [];
        foreach (Node::query()->with('eggTags')->whereKey($ids)->get() as $node) {
            $room = $rooms[$node->id] = new self($node);
            $coming = DB::table('server_transfers')->join('servers', 'servers.id', '=', 'server_transfers.server_id')->whereNull('server_transfers.successful')->where('server_transfers.new_node', $node->id)
                ->where('servers.node_id', '!=', $node->id)->selectRaw('coalesce(sum(servers.memory), 0) as memory, coalesce(sum(servers.disk), 0) as disk')->first();
            $steps = fn (): Builder => DB::table('fleetx_steps')->join('fleetx_runs', 'fleetx_runs.id', '=', 'fleetx_steps.run_id')->whereIn('fleetx_runs.status', Run::ACTIVE)->where('fleetx_runs.kind', 'move')
                ->where('fleetx_steps.to_node_id', $node->id)->whereNull('fleetx_steps.transfer_id')
                ->when($for === null, fn (Builder $query) => $query->whereIn('fleetx_steps.status', ['waiting', 'running']), fn (Builder $query) => $query->where('fleetx_steps.status', 'running')->where('fleetx_steps.id', '!=', $for->id));
            $planned = $steps()->join('servers', 'servers.id', '=', 'fleetx_steps.server_id')->selectRaw('coalesce(sum(servers.memory), 0) as memory, coalesce(sum(servers.disk), 0) as disk')->first();
            $room->memory += (int) $coming->memory + (int) $planned->memory;
            $room->disk += (int) $coming->disk + (int) $planned->disk;
            $taken = [];
            foreach ($steps()->pluck('fleetx_steps.after') as $after) {
                $after = json_decode((string) $after, true);
                $taken += array_flip([(int) ($after['allocation'] ?? 0), ...($after['more'] ?? [])]);
            }
            foreach (DB::table('allocations')->where('node_id', $node->id)->whereNull('server_id')->orderBy('ip')->orderBy('port')->get(['id', 'ip', 'ip_alias', 'port']) as $one) {
                if (! isset($taken[$one->id])) {
                    $room->free[$one->ip][$one->port] = $one->id;
                    $room->alias[$one->ip] ??= $one->ip_alias ?: $one->ip;
                }
            }
        }

        return $rooms;
    }

    public function fits(int $memory, int $disk): bool
    {
        return $this->memory + $memory <= $this->mostMemory && $this->disk + $disk <= $this->mostDisk;
    }

    /** How full it would be, to spread servers evenly. */
    public function load(int $memory, int $disk): float
    {
        return max(($this->memory + $memory) / max(1, $this->mostMemory), ($this->disk + $disk) / max(1, $this->mostDisk));
    }

    public function accepts(Egg $egg): bool
    {
        return $this->eggs[$egg->id] ??= $this->node->acceptsEgg($egg);
    }

    /**
     * Free places for these ports: the same numbers where they are free, and all on one address where that is possible.
     *
     * @param  list<int>  $wanted  the first is the main one
     * @return array{ids: list<int>, places: list<array{0: string|int, 1: int}>, address: string, changed: int}|null null: not enough of them
     */
    public function ports(array $wanted, bool $same): ?array
    {
        $best = null;
        foreach ($this->free as $ip => $ports) {
            $hits = count(array_filter($wanted, fn (int $port): bool => isset($ports[$port])));
            // The address with the most of the same numbers, then the one that has room for all.
            $worth = $hits * 2 + (count($ports) >= count($wanted) ? 1 : 0) + (isset($ports[$wanted[0]]) ? 1 : 0);
            if ($best === null || $worth > $best[0]) {
                $best = [$worth, $ip];
            }
        }
        if ($best === null) {
            return null;
        }
        $order = [$best[1], ...array_diff(array_keys($this->free), [$best[1]])];
        $left = $this->free;
        $found = [];
        foreach ($wanted as $n => $port) {
            $ip = array_find($order, fn (string|int $ip): bool => isset($left[$ip][$port]));
            if ($ip !== null) {
                $found[$n] = [$ip, $port];
                unset($left[$ip][$port]);
            }
        }
        $changed = count($wanted) - count($found);
        if ($same && $changed > 0) {
            return null;
        }
        foreach ($wanted as $n => $port) {
            if (isset($found[$n])) {
                continue;
            }
            $ip = array_find($order, fn (string|int $ip): bool => $left[$ip] !== []);
            if ($ip === null) {
                return null;
            }
            $found[$n] = [$ip, array_key_first($left[$ip])];
            unset($left[$ip][$found[$n][1]]);
        }
        ksort($found);
        $address = $this->alias[$found[0][0]].':'.$found[0][1];

        return ['ids' => array_map(fn (array $one): int => $this->free[$one[0]][$one[1]], $found), 'places' => $found, 'address' => $address, 'changed' => $changed];
    }

    /** @param list<array{0: string|int, 1: int}> $places */
    public function take(int $memory, int $disk, array $places): void
    {
        $this->memory += $memory;
        $this->disk += $disk;
        foreach ($places as [$ip, $port]) {
            unset($this->free[$ip][$port]);
        }
    }
}
