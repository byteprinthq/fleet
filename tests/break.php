<?php

// Like somebody who wants to break it: two at once, twice at once, deleted, killed, taken away in the middle.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;

// "press <moment> <run> <user>": begins a run at a moment. "turn <run>": takes one turn.
if (in_array($argv[1] ?? '', ['press', 'turn'], true)) {
    if ($argv[1] === 'turn') {
        app(Fleet\Worker::class)->turn(Fleet\Run::query()->findOrFail((int) $argv[2]));
        exit(0);
    }
    usleep((int) max(0, ((float) $argv[2] - microtime(true)) * 1_000_000));
    exit((string) ask(User::query()->findOrFail((int) $argv[4]), 'POST', "/runs/$argv[3]/begin", ['per_node' => 2, 'pause_on_fail' => false, 'wait' => 0, 'tell' => false])[0]);
}
$aside = function (string ...$arguments): array {
    $process = proc_open([PHP_BINARY, __FILE__, ...$arguments], [1 => ['pipe', 'w']], $pipes);

    return [$process, $pipes[1]];
};
$both = function (array $first, array $second) use ($aside): array {
    $moment = (string) (microtime(true) + 6);
    $running = array_map(fn (array $one): array => $aside('press', $moment, ...array_map('strval', $one)), [$first, $second]);
    $codes = array_map(fn (array $one): string => substr(trim((string) stream_get_contents($one[1])), -3), $running);
    array_map(fn (array $one): int => proc_close($one[0]), $running);
    sort($codes);

    return $codes;
};

$stand = new Stand;
[$a, $b, $mark] = [$stand->a, $stand->b, $stand->mark];
$off = array_map(fn (int $n): int => $stand->server("$mark $n", [], ['state' => 'offline']), range(1, 6));
$far = array_map(fn (int $n): int => $stand->server("$mark far $n", [], ['state' => 'offline'], node: 1), range(1, 2));

// Two administrators, the same servers, the same moment.
$one = $stand->plan($a, 'start', [], $off);
$two = $stand->plan($b, 'suspend', [], $off);
$codes = $both([$one['id'], $a->id], [$two['id'], $b->id]);
is('two at once: one of them is refused', true, $codes[0] < '300' && $codes[1] >= '400');
is('two at once: one run is active', 1, DB::table('fleetx_runs')->whereIn('id', [$one['id'], $two['id']])->where('status', 'running')->count());
$won = DB::table('fleetx_runs')->whereIn('id', [$one['id'], $two['id']])->where('status', 'running')->value('id');
is('a third plan says who has them', 'blocked in_run', $stand->ends($stand->plan($b, 'stop', [], $off)['id'])[$off[0]]);
ask($a, 'POST', "/runs/$won/stop");
$stand->work($won);
DB::table('servers')->whereIn('id', $off)->update(['status' => null]);
$stand->wings(['servers' => array_fill_keys(array_map(fn (int $id): string => $stand->row($id)->uuid, $off), ['state' => 'offline'])]);

// The same button twice.
$plan = $stand->plan($a, 'start', [], $off);
$stand->wings(['fresh' => true]);
$codes = $both([$plan['id'], $a->id], [$plan['id'], $a->id]);
is('pressed twice: begun once', 1, DB::table('activity_logs')->where('actor_id', $a->id)->where('event', 'admin:fleet.begin')->whereJsonContains('properties->run', $plan['id'])->count());
// Deleted in the middle.
$gone = $off[5];
DB::table('allocations')->where('server_id', $gone)->update(['server_id' => null]);
DB::table('servers')->where('id', $gone)->delete();
$stand->work($plan['id']);
is('each was told once', array_fill(0, 5, 1), array_values(array_count_values(array_column($stand->wings()['seen']['power'], 0))));
is('the deleted one is named, the others are done', [...array_fill(0, 5, 'done'), 'failed gone'], array_values($stand->ends($plan['id'])));
is('it stays in the history without a link', false, collect($stand->run($plan['id'])['steps'])->firstWhere('server', $gone)['there']);
array_pop($off);

// A node goes away in the middle and comes back.
$plan = $stand->plan($a, 'stop', [], [...$off, ...$far]);
$plan = $stand->plan($a, 'restart', [], $off);
$start = $stand->plan($a, 'start', [], $far);
$both2 = $stand->plan($a, 'limits', ['cpu' => ['way' => 'to', 'value' => 150]], [...$off, ...$far]);
$stand->down(1);
$stand->begin($both2['id']);
$stand->work($both2['id'], 12);
$ends = $stand->ends($both2['id']);
is('the node that answers is done', array_fill(0, 5, 'done'), array_map(fn (int $id): string => $ends[$id], $off));
is('the other one waits', ['waiting', 'waiting'], array_map(fn (int $id): string => $ends[$id], $far));
is('the page names the node', ["$mark-b"], $stand->run($both2['id'])['away']);
is('nothing was changed there', 100, $stand->row($far[0])->cpu);
$stand->down();
DB::table('fleetx_runs')->where('id', $both2['id'])->update(['away' => json_encode([$stand->nodes[1] => ['since' => time() - 100, 'next' => time()]])]);
$stand->work($both2['id'], 20);
is('it comes back: done', ['done', 'done'], array_map(fn (int $id): string => $stand->ends($both2['id'])[$id], $far));
$plan = $stand->plan($a, 'limits', ['cpu' => ['way' => 'to', 'value' => 170]], $far);
$stand->down(1);
$stand->begin($plan['id']);
$stand->work($plan['id'], 4);
DB::table('fleetx_runs')->where('id', $plan['id'])->update(['away' => json_encode([$stand->nodes[1] => ['since' => time() - 601, 'next' => time()]])]);
$run = $stand->work($plan['id'], 20);
is('away for ten minutes: failed and over', ['failed node_away', 'failed node_away', 'done'], [...array_values($stand->ends($plan['id'])), $run->status]);
$stand->down();

// The queue is killed in the middle of a turn: hard, while a node is being spoken to.
$stand->wings(['fresh' => true, 'set' => ['start' => 3]]);
$plan = $stand->plan($a, 'kill', [], $off);
$stand->begin($plan['id'], null, ['per_node' => 1]);
[$process] = $aside('turn', (string) $plan['id']);
for ($n = 0; $n < 200 && DB::table('fleetx_steps')->where('run_id', $plan['id'])->whereIn('status', ['running', 'done'])->doesntExist(); $n++) {
    usleep(50_000);
}
proc_terminate($process, 9);
proc_close($process);
is('killed: not over', true, in_array('waiting', $stand->ends($plan['id']), true));
DB::table('fleetx_runs')->where('id', $plan['id'])->update(['next_at' => time() - 120]);
is('the scheduler sees it', true, Fleet\Work::waits());
$stand->work($plan['id'], 40);
is('it goes on to the end', array_fill(0, 5, 'done'), array_values($stand->ends($plan['id'])));
is('nothing waits any more', null, DB::table('fleetx_runs')->where('id', $plan['id'])->value('next_at'));
$stand->wings(['set' => ['start' => 0.3]]);
// Killed right after a reinstallation was said: never a second time on a guess.
$plan = $stand->plan($a, 'reinstall', [], [$off[0]]);
$stand->begin($plan['id'], null, ['sure' => 1]);
DB::table('fleetx_steps')->where('run_id', $plan['id'])->update(['status' => 'running', 'phase' => 'saying', 'begun_at' => time()]);
$stand->work($plan['id']);
is('reinstallation: unclear is said to be unclear', 'failed unclear', $stand->ends($plan['id'])[$off[0]]);
is('an old job does nothing', null, (function () use ($plan): ?string {
    $old = new Fleet\Turn($plan['id'], 0);
    $old->handle(app(Fleet\Worker::class));

    return null;
})());

// Rights taken away in the middle.
$plan = $stand->plan($b, 'start', [], $off);
$stand->begin($plan['id'], $b, ['per_node' => 1]);
$run = $stand->work($plan['id'], 30, function () use ($plan, $b, $stand): void {
    if (in_array('done', $stand->ends($plan['id']), true)) {
        DB::table('users')->where('id', $b->id)->update(['root_admin' => 0]);
    }
});
is('without rights nothing more begins', ['paused', 'no_right'], [$run->status, $run->reason]);
is('some were done, some wait', [true, true], [in_array('done', $stand->ends($plan['id']), true), in_array('waiting', $stand->ends($plan['id']), true)]);
is('they cannot go on', 403, ask($b, 'POST', "/runs/{$plan['id']}/go")[0]);
is('somebody else can', 'running', ask($a, 'POST', "/runs/{$plan['id']}/go")[1]['status']);
$stand->work($plan['id'], 30);
is('and it ends', array_fill(0, 5, 'done'), array_values($stand->ends($plan['id'])));
DB::table('users')->where('id', $b->id)->update(['root_admin' => 1]);

// Pause, go on, stop; pause when one fails.
$plan = $stand->plan($a, 'stop', [], $off);
$stand->begin($plan['id'], null, ['per_node' => 1]);
$stand->work($plan['id'], 20, fn () => ! in_array('done', $stand->ends($plan['id']), true));
ask($a, 'POST', "/runs/{$plan['id']}/pause");
$run = $stand->work($plan['id'], 10);
$count = array_count_values(DB::table('fleetx_steps')->where('run_id', $plan['id'])->pluck('status')->all());
is('paused: what began is finished, nothing new', ['paused', true, false], [$run->status, ($count['waiting'] ?? 0) > 0, isset($count['running'])]);
ask($a, 'POST', "/runs/{$plan['id']}/stop");
$run = $stand->work($plan['id'], 10);
is('stopped: the rest is left', ['stopped', $count['waiting'] ?? 0], [$run->status, DB::table('fleetx_steps')->where('run_id', $plan['id'])->where('status', 'left')->count()]);
is('stopped: cannot go on', 'stopped', ask($a, 'POST', "/runs/{$plan['id']}/go")[1]['status']);
$stand->wings(['servers' => array_fill_keys(array_map(fn (int $id): string => $stand->row($id)->uuid, $off), ['state' => 'offline', 'crash' => true])]);
$lost = $stand->server("$mark nowhere", [], null);
$plan = $stand->plan($a, 'start', [], [$lost, $off[0]]);
$stand->begin($plan['id'], null, ['pause_on_fail' => true, 'per_node' => 1]);
$run = $stand->work($plan['id'], 10);
is('pause when one fails', ['paused', 'failed', 'waiting'], [$run->status, $run->reason, $stand->ends($plan['id'])[$off[0]]]);
ask($a, 'POST', "/runs/{$plan['id']}/stop");
$stand->work($plan['id'], 5);

// Later, and an old plan.
$plan = $stand->plan($a, 'suspend', [], [$off[1]]);
$stand->begin($plan['id'], null, ['wait' => 10]);
$stand->work($plan['id'], 1);
is('later: nothing yet', [null, true], [$stand->row($off[1])->status, $stand->run($plan['id'])['begin_at'] > time() + 500]);
ask($a, 'POST', "/runs/{$plan['id']}/stop");
$stand->work($plan['id'], 5);
$plan = $stand->plan($a, 'suspend', [], [$off[1]]);
DB::table('fleetx_runs')->where('id', $plan['id'])->update(['created_at' => now()->subHours(2)]);
is('an old plan is not begun', true, $stand->begin($plan['id'])[0] >= 400);
is('it can be thrown away', true, ask($a, 'DELETE', "/runs/{$plan['id']}")[0] < 300 && DB::table('fleetx_runs')->where('id', $plan['id'])->doesntExist());

// The owners are told.
if (Fleet\Tell::can()) {
    $plan = $stand->plan($a, 'limits', ['cpu' => ['way' => 'to', 'value' => 190]], [$off[1], $off[2]]);
    $stand->begin($plan['id'], null, ['tell' => true]);
    $ids = json_decode((string) DB::table('fleetx_runs')->where('id', $plan['id'])->value('news'), true) ?: [];
    is('one note for the owners', 1, count($ids));
    $stand->work($plan['id']);
    $note = News\Models\Note::query()->find($ids[0] ?? 0);
    is('it ends with the work', true, $note !== null && ! $note->ends_at->isFuture());
} else {
    echo "News is not there: telling the owners was not tried\n";
}
done();
