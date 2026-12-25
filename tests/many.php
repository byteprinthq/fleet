<?php

// 5,000 servers, or as many as the first argument says. All of it in one transaction that is taken back.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$stand = new Stand;
$a = $stand->a;
$many = (int) ($argv[1] ?? 5000);
$egg = DB::table('eggs')->orderBy('id')->first();
DB::beginTransaction();
$ports = $servers = [];
foreach (range(1, $many) as $n) {
    $ports[] = ['node_id' => $stand->nodes[$n % 2], 'ip' => '127.0.0.1', 'port' => 1024 + $n, 'created_at' => now(), 'updated_at' => now()];
}
foreach (array_chunk($ports, 1000) as $some) {
    DB::table('allocations')->insert($some);
}
$ids = DB::table('allocations')->whereIn('node_id', $stand->nodes)->orderBy('id')->get(['id', 'node_id']);
foreach ($ids as $n => $port) {
    $uuid = (string) Str::uuid();
    $servers[] = ['uuid' => $uuid, 'uuidShort' => substr($uuid, 0, 8), 'node_id' => $port->node_id, 'name' => "$stand->mark ".($n * 7919 % $many), 'description' => '', 'owner_id' => $stand->users[$n % 3], 'memory' => 512 + $n, 'swap' => 0, 'disk' => 1024 + $n, 'io' => 500, 'cpu' => 100,
        'allocation_id' => $port->id, 'nest_id' => $egg->nest_id, 'egg_id' => $egg->id, 'startup' => 'x', 'image' => 'x', 'created_at' => now(), 'updated_at' => now()];
}
foreach (array_chunk($servers, 500) as $some) {
    DB::table('servers')->insert($some);
}
DB::statement('update allocations join servers on servers.allocation_id = allocations.id set allocations.server_id = servers.id where servers.node_id in (?, ?)', $stand->nodes);
$known = [];
foreach (DB::table('servers')->whereIn('node_id', $stand->nodes)->get(['uuid', 'node_id']) as $n => $one) {
    $known[$one->uuid] = ['port' => DB::table('nodes')->where('id', $one->node_id)->value('daemonListen'), 'state' => $n % 3 ? 'running' : 'offline', 'memory' => $n << 18, 'disk' => 1 << 29];
}
$stand->wings(['servers' => $known]);
unset($known, $servers, $ports, $ids);
printf("the test itself: %d MB\n", memory_get_usage() >> 20);
$time = function (string $what, int $most, callable $work): mixed {
    $best = INF;
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    foreach ([1, 2, 3] as $n) {
        $start = microtime(true);
        $said = $work();
        $best = min($best, (microtime(true) - $start) * 1000);
    }
    printf("%s, %d MB of its own: %d ms\n", $what, (memory_get_peak_usage() - $before) >> 20, $best);
    is("$what within $most ms", true, $best <= $most);

    return $said;
};
$list = fn (array $filter): array => ask($a, 'GET', '/servers', $filter)[1];
is('all are there', true, $time('first page', 1500, fn (): array => $list([]))['count'] >= $many);
is('all found by name', $many, $time('search', 1500, fn (): array => $list(['q' => $stand->mark]))['count']);
$time('sorted by memory, grouped by owner', 1500, fn (): array => $list(['sort' => 'memory', 'down' => 1, 'group' => 'owner']));
is('the last page', 50, count($time('last page', 1500, fn (): array => $list(['q' => $stand->mark, 'page' => $many / 50]))['servers']));
$time('filters and labels', 1500, fn (): array => ask($a, 'GET', '/about')[1]);
$time('sorted by memory in use, both nodes asked anew', 6000, function () use ($stand, $list): array {
    $stand->forget();

    return $list(['q' => $stand->mark, 'sort' => 'memory_use', 'down' => 1]);
});
$time('the same a moment later', 1500, fn (): array => $list(['q' => $stand->mark, 'sort' => 'memory_use', 'down' => 1]));
is('those that run', intdiv($many * 2, 3), $list(['q' => $stand->mark, 'state' => ['running']])['count']);
$made = null;
$plan = $time('plan: limits of all', 8000, function () use ($a, $stand, &$made): array {
    return $made = ask($a, 'POST', '/runs', ['kind' => 'limits', 'input' => ['memory' => ['way' => 'by', 'value' => 256]], 'filter' => ['q' => $stand->mark], 'except' => []]);
});
is('the plan has all', $many, DB::table('fleetx_steps')->where('run_id', $made[1]['id'] ?? 0)->count());
$time('look at that plan', 1000, fn (): array => ask($a, 'GET', "/runs/{$made[1]['id']}", ['page' => 3])[1]);
$start = microtime(true);
[$code, $said] = ask($a, 'POST', "/runs/{$made[1]['id']}/begin", ['per_node' => 5, 'pause_on_fail' => false, 'wait' => 0, 'tell' => false]);
printf("begin: %d ms\n", (microtime(true) - $start) * 1000);
is('begun', [200, []], [$code, $said]);
$start = microtime(true);
app(Fleet\Worker::class)->turn(Fleet\Run::query()->findOrFail($made[1]['id']));
$took = microtime(true) - $start;
$did = DB::table('fleetx_steps')->where('run_id', $made[1]['id'])->where('status', 'done')->count();
printf("limits changed in one turn of %.1f s: %d, so all take about %.1f min\n", $took, $did, $many / max(1, $did) * $took / 60);
is('and none went wrong', 0, DB::table('fleetx_steps')->where('run_id', $made[1]['id'])->where('status', 'failed')->count());
$start = microtime(true);
config(['queue.default' => 'redis']);
is('the minute question costs nothing', false, Fleet\Work::waits());
printf("question of every minute: %.1f ms\n", (microtime(true) - $start) * 1000);
// The history, a thousand pieces of work long: 25 to a page, the newest first.
$row = (array) DB::table('fleetx_runs')->find($made[1]['id']);
unset($row['id']);
foreach (array_chunk(array_fill(0, 1000, ['status' => 'done'] + $row), 100) as $some) {
    DB::table('fleetx_runs')->insert($some);
}
$all = DB::table('fleetx_runs')->where('status', '!=', 'draft')->count();
$history = fn (int $page): array => ask($a, 'GET', '/runs', ['page' => $page])[1];
$first = $time('history, first page', 1500, fn (): array => $history(1));
is('25 to a page, all counted', [25, $all, (int) ceil($all / 25)], [count($first['runs']), $first['count'], $first['pages']]);
is('the newest first', (int) DB::table('fleetx_runs')->max('id'), $first['runs'][0]['id']);
$second = $history(2)['runs'];
is('the second page goes on where the first ends', [25, true], [count($second), max(array_column($second, 'id')) < min(array_column($first['runs'], 'id'))]);
is('the last page has the rest', $all % 25 ?: 25, count($time('history, last page', 1500, fn (): array => $history($first['pages']))['runs']));
is('after the last there is nothing', [], $history($first['pages'] + 1)['runs']);
is('page 0 is refused', 422, ask($a, 'GET', '/runs', ['page' => 0])[0]);
printf("memory at most: %d MB\n", memory_get_peak_usage(true) >> 20);
done();
