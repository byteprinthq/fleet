<?php

// Moving between two pretended nodes: what the plan says, how many at a time, what happens when one fails.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;

$stand = new Stand;
[$a, $mark] = [$stand->a, $stand->mark];
$to = fn (array $more = []): array => ['to' => [$stand->nodes[1]], 'same_ports' => false, 'start_again' => true, 'ignore_tags' => true, ...$more];
$big = $stand->server("$mark big", ['disk' => 9000], ['state' => 'running', 'disk' => 8000 << 20], ports: 2);
$small = $stand->server("$mark small", ['disk' => 1000], ['state' => 'offline', 'disk' => 10 << 20]);
$middle = $stand->server("$mark middle", ['disk' => 3000], ['state' => 'running', 'disk' => 2000 << 20]);
$huge = $stand->server("$mark huge", ['memory' => 20000], ['state' => 'offline']);
$there = $stand->server("$mark there", [], ['state' => 'offline'], node: 1);
$all = [$big, $small, $middle, $huge, $there];
$status = fn (array $plan, int $id): string => $stand->ends($plan['id'])[$id];

// Ports: one for each is there only at first.
$port = DB::table('allocations')->where('server_id', $small)->value('port');
$stand->port(1, $port);
$plan = $stand->plan($a, 'move', $to(), $all);
is('too large for the node', 'blocked no_room', $status($plan, $huge));
is('stands there already', 'blocked same_node', $status($plan, $there));
is('one free port: one goes', 1, $plan['sums']['can']);
foreach (range(1, 6) as $n) {
    $stand->port(1);
}
is('only with the same port', [$small], array_keys(array_filter($stand->ends($stand->plan($a, 'move', $to(['same_ports' => true]), $all)['id']), fn (string $end): bool => $end === 'waiting')));
DB::table('nodes')->where('id', $stand->nodes[1])->update(['maintenance_mode' => 1]);
is('target in maintenance', 'blocked target_maintenance', $status($stand->plan($a, 'move', $to(), $all), $small));
DB::table('nodes')->where('id', $stand->nodes[1])->update(['maintenance_mode' => 0]);
$stand->down(1);
is('target does not answer', 'blocked target_away', $status($stand->plan($a, 'move', $to(), $all), $small));
$stand->down();

$plan = $stand->plan($a, 'move', $to(), $all);
is('three go', 3, $plan['sums']['can']);
$node = collect($plan['sums']['nodes'])->firstWhere('id', $stand->nodes[1]);
is('the room there, before and after', [1024, 1024 * 4], $node['memory']);
is('nothing is promised twice', 4, DB::table('fleetx_steps')->where('run_id', $plan['id'])->where('status', 'waiting')->get()->flatMap(fn ($one) => [json_decode($one->after)->allocation, ...json_decode($one->after)->more])->unique()->count());
$before = DB::table('allocations')->where('server_id', $big)->pluck('id')->all();
$stand->wings(['fresh' => true, 'set' => ['move' => 1.5]]);
$stand->begin($plan['id'], null, ['per_node' => 1]);
$early = null;
$stand->work($plan['id'], 60, function () use (&$early, $stand, $small): void {
    // While the transfer runs, it is not said to be done.
    if (DB::table('server_transfers')->where('server_id', $small)->whereNull('successful')->exists()) {
        $early ??= DB::table('fleetx_steps')->where('server_id', $small)->orderByDesc('id')->value('status');
    }
});
$seen = $stand->wings()['seen'];
is('all three moved', ['done', 'done', 'done'], array_map(fn (int $id): string => $status($plan, $id), [$big, $small, $middle]));
is('not said before the panel says so', 'running', $early);
is('small ones first', [$stand->row($small)->uuid, $stand->row($middle)->uuid, $stand->row($big)->uuid], $seen['order']);
is('one at a time', 1, $seen['most_moves']);
is('the panel says where they are', array_fill(0, 3, $stand->nodes[1]), array_map(fn (int $id): int => $stand->row($id)->node_id, [$big, $small, $middle]));
is('the same port where it was free', $port, DB::table('allocations')->where('server_id', $small)->value('port'));
is('two ports stay two', 2, DB::table('allocations')->where('server_id', $big)->where('node_id', $stand->nodes[1])->count());
is('the old ports are free', 0, DB::table('allocations')->whereIn('id', $before)->whereNotNull('server_id')->count());
is('what ran runs again, the other stays off', ['running', 'offline', 'running'], array_map(fn (int $id): string => $stand->live($id)['state'], [$big, $small, $middle]));

// Back again, two at a time, one fails.
DB::table('servers')->where('id', $huge)->update(['memory' => 100]);
foreach (range(1, 6) as $n) {
    $stand->port(0);
}
$stand->wings(['fresh' => true, 'servers' => [$stand->row($middle)->uuid => ['fail_move' => true]]]);
$back = fn (array $more = []): array => $to(['to' => [$stand->nodes[0]], ...$more]);
$plan = $stand->plan($a, 'move', $back(), [$big, $small, $middle, $there]);
$stand->begin($plan['id'], null, ['per_node' => 2]);
$stand->work($plan['id'], 60);
is('one fails, the others go on', [$small => 'done', $there => 'done', $middle => 'failed move_failed', $big => 'done'], array_replace([$small => 0, $there => 0, $middle => 0, $big => 0], $stand->ends($plan['id'])));
is('two at a time', 2, $stand->wings()['seen']['most_moves']);
is('the one that failed is where it was, and runs', [$stand->nodes[1], true], [$stand->row($middle)->node_id, in_array($stand->live($middle)['state'], ['running', 'starting'], true)]);
is('its new port is free again', 0, DB::table('allocations')->where('server_id', $middle)->where('node_id', $stand->nodes[0])->count());

// The node hears it, but the answer is lost: never twice, never "done" without the panel.
$stand->wings(['fresh' => true, 'set' => ['silent' => true], 'servers' => [$stand->row($middle)->uuid => ['fail_move' => false]]]);
$plan = $stand->plan($a, 'move', $back(), [$middle]);
$stand->begin($plan['id']);
$stand->work($plan['id'], 30);
$end = $status($plan, $middle);
is('an answer that got lost is not called done', true, $end !== 'done' || $stand->row($middle)->node_id === $stand->nodes[0]);
is('and it is said once', 1, count($stand->wings()['seen']['order']));
$stand->wings(['set' => ['silent' => false]]);

// Room that is gone between the plan and the doing.
$late = $stand->server("$mark late", ['memory' => 4000], ['state' => 'running']);
$plan = $stand->plan($a, 'move', $to(), [$late]);
$stand->server("$mark in the way", ['memory' => 15000], ['state' => 'offline'], node: 1);
$stand->begin($plan['id'], null, ['pause_on_fail' => true]);
$run = $stand->work($plan['id'], 30);
is('no room any more: not moved, and still running', ['failed no_room', $stand->nodes[0], true], [$status($plan, $late), $stand->row($late)->node_id, in_array($stand->live($late)['state'], ['running', 'starting'], true)]);

// The target goes away after the server was stopped for its move: it does not stay off.
DB::table('servers')->where('node_id', $stand->nodes[1])->update(['memory' => 100]);
$stand->wings(['set' => ['stop' => 2]]);
$plan = $stand->plan($a, 'move', $to(), [$late]);
$stand->begin($plan['id']);
$stand->work($plan['id'], 10, fn (): bool => $stand->live($late)['state'] !== 'stopping');
$stand->down(1);
$stand->work($plan['id'], 5);
is('it waits for the target at first', 'running', $status($plan, $late));
DB::table('fleetx_steps')->where('run_id', $plan['id'])->update(['sent_at' => time() - 300]);
$stand->work($plan['id'], 10);
is('then it is given up and started again', ['failed target_away', true], [$status($plan, $late), in_array($stand->live($late)['state'], ['running', 'starting'], true)]);
$stand->down();

// A transfer that the panel never hears the end of (both nodes restarted): the plan does not wait behind it for a day.
$stand->wings(['fresh' => true, 'set' => ['move' => 600, 'stop' => 0.2]]);
DB::table('nodes')->where('id', $stand->nodes[1])->update(['memory' => 100000]);
$first = $stand->server("$mark mute", ['disk' => 1], ['state' => 'offline', 'disk' => 1]);
$second = $stand->server("$mark after it", ['disk' => 2], ['state' => 'offline', 'disk' => 2 << 20]);
foreach (range(1, 4) as $n) {
    $stand->port(1);
}
$plan = $stand->plan($a, 'move', $to(), [$first, $second]);
$stand->begin($plan['id'], null, ['per_node' => 1]);
$stand->work($plan['id'], 3);
is('one at a time', ['running', 'waiting'], [$status($plan, $first), $status($plan, $second)]);
DB::table('fleetx_steps')->where('run_id', $plan['id'])->where('server_id', $first)->update(['sent_at' => time() - 4000]);
$stand->work($plan['id'], 4);
is('a silent one is marked and does not hold the others', [true, 'running'], [(bool) (json_decode((string) DB::table('fleetx_steps')->where('run_id', $plan['id'])->where('server_id', $first)->value('facts'))->quiet ?? false), $status($plan, $second)]);

// A move that broke off may have left files on the target; the next plan says so.
$broke = $stand->server("$mark broke", ['disk' => 1], ['state' => 'offline', 'disk' => 1]);
$stand->wings(['set' => ['move' => 0.2], 'servers' => [$stand->row($broke)->uuid => ['fail_move' => true]]]);
$plan = $stand->plan($a, 'move', $to(), [$broke]);
$leftover = fn (array $plan): bool => isset(json_decode((string) DB::table('fleetx_steps')->where('run_id', $plan['id'])->value('notes'))->leftover);
is('nothing left before', false, $leftover($plan));
$stand->begin($plan['id']);
$stand->work($plan['id'], 20);
is('it broke off', 'failed move_failed', $status($plan, $broke));
is('the next plan says what may be there', true, $leftover($stand->plan($a, 'move', $to(), [$broke])));
done();
