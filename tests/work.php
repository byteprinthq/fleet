<?php

// Lists, labels, plans, limits, owners, power, suspension and reinstallation, on two pretended nodes.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;

$stand = new Stand;
[$a, $b, $guest] = [$stand->a, $stand->b, $stand->guest];
$base = 1048576;

// Who gets in.
foreach ([['GET', '/about'], ['GET', '/servers'], ['GET', '/runs'], ['POST', '/runs'], ['POST', '/labels'], ['POST', '/labelled'], ['POST', '/views'], ['POST', '/runs/1/begin'], ['POST', '/runs/1/stop'], ['DELETE', '/runs/1']] as [$method, $url]) {
    is("no administrator, $method $url", 403, ask($guest, $method, $url)[0]);
}

$mark = $stand->mark;
$one = $stand->server("$mark one <script>alert(1)</script>", ['memory' => 1024], ['state' => 'running', 'memory' => 900 * $base, 'disk' => 1500 * $base]);
$two = $stand->server("$mark two 100%_\\", ['memory' => 2048], ['state' => 'offline']);
$three = $stand->server("$mark three", ['memory' => 0, 'cpu' => 0], ['state' => 'running', 'memory' => 100 * $base]);
$four = $stand->server("$mark four", ['status' => 'suspended'], ['state' => 'offline']);
$five = $stand->server("$mark five", ['status' => 'installing'], ['state' => 'offline'], node: 1);
$all = [$one, $two, $three, $four, $five];

// The list.
$list = fn (array $filter): array => ask($a, 'GET', '/servers', ['q' => $mark, ...$filter])[1];
$names = fn (array $filter): array => array_column($list($filter)['servers'], 'id');
is('five are there', 5, $list([])['count']);
is('markup stays a text', "$mark one <script>alert(1)</script>", $list(['q' => "$mark script"])['servers'][0]['name'] ?? null);
is('% and _ are letters', [$two], $names(['q' => "$mark 100%_\\"]));
is('% alone finds only %', [$two], $names(['q' => "$mark %"]));
is('one node', [$five], $names(['node' => [$stand->nodes[1]]]));
// Without a limit is the most there is.
is('most memory first', [$three, $two], array_slice($names(['sort' => 'memory', 'down' => 1, 'state' => ['running', 'offline']]), 0, 2));
is('those that run', [$one, $three], collect($names(['state' => ['running']]))->sort()->values()->all());
is('sorted by use', $one, $names(['sort' => 'memory_use', 'down' => 1])[0]);
is('suspended and installing', [$four, $five], collect($names(['state' => ['suspended', 'installing']]))->sort()->values()->all());
is('by address', [$one], $names(['q' => "$mark ".DB::table('allocations')->where('server_id', $one)->value('port')]));
is('groups', 2, count($list(['group' => 'node'])['groups']));
is('a sort nobody knows', 422, ask($a, 'GET', '/servers', ['sort' => 'password'])[0]);
is('a page far away', 5, count($list(['page' => 9999])['servers']));
$states = ask($a, 'GET', '/states', ['ids' => $all])[1];
is('states', ['running', 'offline', 'running', 'suspended', 'installing'], array_map(fn (int $id): ?string => $states[$id]['state'] ?? null, $all));

// Labels and views.
[$code, $label] = ask($a, 'POST', '/labels', ['name' => "$mark <b>", 'colour' => 'chart-2']);
$id = DB::table('fleetx_labels')->where('name', "$mark <b>")->value('id');
$stand->labels[] = $id;
is('a label', true, $code < 300 && $id !== null);
is('the same name twice', true, ask($a, 'POST', '/labels', ['name' => "$mark <b>", 'colour' => 'plain'])[0] >= 400);
is('a colour of my own', 422, ask($a, 'POST', '/labels', ['name' => "$mark x", 'colour' => 'red;}'])[0]);
is('labelled by filter', true, ask($a, 'POST', '/labelled', ['on' => [$id], 'off' => [], 'filter' => ['q' => $mark], 'except' => [$five]])[0] < 300);
is('all but one have it', 4, $list(['label' => [$id]])['count']);
is('without a label', [$five], $names(['label' => [0]]));
ask($a, 'POST', '/labelled', ['on' => [], 'off' => [$id], 'ids' => [$one]]);
is('taken off one', 3, $list(['label' => [$id]])['count']);
ask($a, 'POST', '/views', ['name' => 'mine', 'shared' => true, 'filter' => ['q' => $mark]]);
$view = DB::table('fleetx_views')->where('user_id', $a->id)->value('id');
is('the other one sees it', true, in_array($view, array_column(ask($b, 'GET', '/about')[1]['views'], 'id'), true));
ask($b, 'DELETE', "/views/$view");
is('and cannot delete it', true, DB::table('fleetx_views')->where('id', $view)->exists());

// Numbers that make no sense.
foreach ([
    'nothing' => [[], 400], 'below nothing' => [['memory' => ['way' => 'to', 'value' => -1]], 400], 'a word' => [['memory' => ['way' => 'to', 'value' => 'x']], 422], 'a text of digits' => [['memory' => ['way' => 'to', 'value' => '5']], 422],
    'far too much' => [['memory' => ['way' => 'to', 'value' => PHP_INT_MAX]], 422], 'a half' => [['memory' => ['way' => 'to', 'value' => 1.5]], 422], 'by 0' => [['memory' => ['way' => 'by', 'value' => 0]], 400],
] as $what => [$input, $code]) {
    is("limits, $what", $code, $stand->plan($a, 'limits', $input, [$one])['code'] ?? 200);
}
is('no server', true, ($stand->plan($a, 'start', [], [999999999])['code'] ?? 200) >= 400);
is('a kind nobody knows', 422, $stand->plan($a, 'dance', [], [$one])['code'] ?? 200);

// The plan for limits says what is so.
$plan = $stand->plan($a, 'limits', ['memory' => ['way' => 'by', 'value' => -512], 'disk' => ['way' => 'to', 'value' => 1000]], $all);
is('plan: what goes', ['blocked unlimited', 'waiting', 'waiting'], [$stand->ends($plan['id'])[$three], $stand->ends($plan['id'])[$one], $stand->ends($plan['id'])[$two]]);
$first = collect($plan['steps'])->firstWhere('server', $one);
is('plan: before and after', [['memory' => 1024, 'disk' => 2048], ['memory' => 512, 'disk' => 1000]], [array_intersect_key($first['before'], ['memory' => 0, 'disk' => 0]), array_intersect_key($first['after'], ['memory' => 0, 'disk' => 0])]);
is('plan: files and memory are more', ['disk_full', 'memory_full'], array_keys($first['notes']));
is('plan: nothing happened', 1024, $stand->row($one)->memory);
is('less than nothing', 'blocked too_small', $stand->ends($stand->plan($a, 'limits', ['memory' => ['way' => 'by', 'value' => -1024]], [$one])['id'])[$one]);
is('more than there is', 'blocked too_large', $stand->ends($stand->plan($a, 'limits', ['memory' => ['way' => 'by', 'value' => 99_999_999]], [$one])['id'])[$one]);

// Done, changed by somebody else in between, and taken back.
$plan = $stand->plan($a, 'limits', ['memory' => ['way' => 'to', 'value' => 3000], 'backups' => ['way' => 'by', 'value' => 2]], [$one, $two]);
DB::table('servers')->where('id', $two)->update(['memory' => 2222]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('limits: done, and the changed one is left alone', [$one => 'done', $two => 'failed changed'], $stand->ends($plan['id']));
$row = $stand->row($one);
is('limits: only what was asked changed', [3000, 3, 2, 3, 2048, 500, 0, 100], [$row->memory, $row->backup_limit, $row->database_limit, $row->allocation_limit, $row->disk, $row->io, $row->swap, $row->cpu]);
is('limits: others stay', 2222, $stand->row($two)->memory);
[$code, $back] = ask($a, 'POST', "/runs/{$plan['id']}/undo");
is('a way back', true, $code < 300);
$stand->begin($back['id']);
$stand->work($back['id']);
is('taken back', [1024, 1], [$stand->row($one)->memory, $stand->row($one)->backup_limit]);
is('it is said that it was taken back', $back['id'], $stand->run($plan['id'])['undone_by']);
[, $again] = ask($a, 'POST', "/runs/{$plan['id']}/again");
is('the failed one again', [$two => 'waiting'], $stand->ends($again['id']));
$stand->begin($again['id']);
$stand->work($again['id']);
is('and now it goes', 3000, $stand->row($two)->memory);

// Owner.
$plan = $stand->plan($a, 'owner', ['user_id' => $b->id], [$one, $two]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('another owner', [$b->id, $b->id], [$stand->row($one)->owner_id, $stand->row($two)->owner_id]);
$back = ask($a, 'POST', "/runs/{$plan['id']}/undo")[1]['id'];
$stand->begin($back);
$stand->work($back);
is('the old owner', $guest->id, $stand->row($one)->owner_id);
is('somebody who does not exist', 422, $stand->plan($a, 'owner', ['user_id' => 999999999], [$one])['code'] ?? 200);

// Power.
$plan = $stand->plan($a, 'start', [], [$one, $two, $four, $five]);
is('start: who can', [$one => 'blocked is_running', $two => 'waiting', $four => 'blocked suspended', $five => 'blocked installing'], $stand->ends($plan['id']));
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('start: runs, says the node', ['done', 'running'], [$stand->ends($plan['id'])[$two], $stand->live($two)['state']]);
$plan = $stand->plan($a, 'restart', [], [$one, $two]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('restart', [$one => 'done', $two => 'done'], $stand->ends($plan['id']));
$stand->wings(['servers' => [$stand->row($one)->uuid => ['stubborn' => true]]]);
$plan = $stand->plan($a, 'stop', [], [$one, $two]);
$stand->begin($plan['id']);
$stand->work($plan['id'], 6);
is('stop: never said to be done before it is', [$one => 'running', $two => 'done'], $stand->ends($plan['id']));
DB::table('fleetx_steps')->where('run_id', $plan['id'])->where('server_id', $one)->update(['sent_at' => time() - 181]);
$stand->work($plan['id']);
is('stop: after three minutes', 'failed still_running', $stand->ends($plan['id'])[$one]);
$plan = $stand->plan($a, 'kill', [], [$one, $two]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('force stop', [$one => 'done', $two => 'blocked is_stopped'], $stand->ends($plan['id']));
$gone = $stand->server("$mark unknown", [], null);
$plan = $stand->plan($a, 'start', [], [$gone]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('a server its node does not know', 'failed not_there', $stand->ends($plan['id'])[$gone]);

// Suspend and back.
$plan = $stand->plan($a, 'suspend', [], [$one, $four]);
is('suspended already', 'blocked is_suspended', $stand->ends($plan['id'])[$four]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('suspended', 'suspended', $stand->row($one)->status);
$plan = $stand->plan($a, 'unsuspend', [], [$one, $two]);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('and back', null, $stand->row($one)->status);

// Reinstall: asks twice.
$stand->wings(['servers' => [$stand->row($two)->uuid => ['fail_install' => true]]]);
$plan = $stand->plan($a, 'reinstall', [], [$one, $two]);
is('reinstall without the number', true, $stand->begin($plan['id'])[0] >= 400);
is('reinstall with a wrong number', true, $stand->begin($plan['id'], null, ['sure' => 3])[0] >= 400);
is('nothing was touched', null, $stand->row($one)->status);
is('reinstall with the right one', true, $stand->begin($plan['id'], null, ['sure' => 2])[0] < 300);
$stand->work($plan['id'], 60);
is('one worked, one script failed', [$one => 'done', $two => 'failed script_failed'], $stand->ends($plan['id']));

// One command to many: only those that run hear it, and each says how it went.
$run = $stand->server("$mark hears", [], ['state' => 'running']);
$off = $stand->server("$mark deaf", [], ['state' => 'offline']);
is('a command of two lines', 422, $stand->plan($a, 'command', ['command' => "say hi\nstop"], [$run])['code'] ?? 200);
is('no command', 422, $stand->plan($a, 'command', ['command' => ''], [$run])['code'] ?? 200);
is('commands are not for others', 403, ask($guest, 'POST', '/runs', ['kind' => 'command', 'input' => ['command' => 'list'], 'ids' => [$run]])[0]);
$plan = $stand->plan($a, 'command', ['command' => 'say hello; all'], [$run, $off, $four]);
is('command: the plan', [$run => 'waiting', $off => 'blocked is_stopped', $four => 'blocked suspended'], $stand->ends($plan['id']));
is('nothing was said yet', [], $stand->wings()['seen']['commands']);
$stand->begin($plan['id']);
$stand->work($plan['id']);
is('command: said', [$run => 'done', $off => 'blocked is_stopped', $four => 'blocked suspended'], $stand->ends($plan['id']));
is('command: as it was typed, once', [[$stand->row($run)->uuid, ['say hello; all']]], $stand->wings()['seen']['commands']);
is('command: in the log of the server', true, DB::table('activity_logs')->where('actor_id', $a->id)->where('event', 'server:console.command')->exists());

// Deleting many asks for their number.
$x = $stand->server("$mark goes one", [], ['state' => 'offline']);
$y = $stand->server("$mark goes two", [], ['state' => 'running']);
is('delete is not for others', 403, ask($guest, 'POST', '/runs', ['kind' => 'delete', 'ids' => [$x]])[0]);
$plan = $stand->plan($a, 'delete', [], [$x, $y]);
is('delete: the plan', [$x => 'waiting', $y => 'waiting'], $stand->ends($plan['id']));
is('delete without the number', true, $stand->begin($plan['id'])[0] >= 400);
is('delete with a wrong number', true, $stand->begin($plan['id'], null, ['sure' => 1])[0] >= 400);
is('both are still there', 2, DB::table('servers')->whereIn('id', [$x, $y])->count());
is('delete with the right one', true, $stand->begin($plan['id'], null, ['sure' => 2])[0] < 300);
$stand->work($plan['id']);
is('deleted', [0, ['done', 'done']], [DB::table('servers')->whereIn('id', [$x, $y])->count(), array_values($stand->ends($plan['id']))]);

// Every plan and every begin is written in the panel's log.
is('who did it', true, DB::table('activity_logs')->where('actor_id', $a->id)->where('event', 'admin:fleet.begin')->count() >= 8);
is('and to which server', true, DB::table('activity_logs')->where('actor_id', $a->id)->where('event', 'admin:server.build')->exists());
done();
