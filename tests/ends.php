<?php

// End dates: letters, grace, suspension, renewing, deletion only where it was typed, rights asked again, on two pretended nodes.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Fleet\End;
use Fleet\Ends;
use Fleet\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

Notification::fake();
$stand = new Stand;
[$a, $b, $guest] = [$stand->a, $stand->b, $stand->guest];
$mark = $stand->mark;
$day = 86_400;
$one = $stand->server("$mark one", [], ['state' => 'running']);
$two = $stand->server("$mark two", [], ['state' => 'offline']);
$three = $stand->server("$mark three", ['status' => 'suspended'], ['state' => 'offline']);
$set = fn (array $ids, array $more = [], $who = null): array => ask($who ?? $a, 'POST', '/ends', ['ids' => $ids, 'ends_at' => time() + 10 * $day, 'grace' => 3, 'remind' => [7, 1], 'delete_after' => null, ...$more]);
$end = fn (int $id): ?End => End::query()->find($id);
$letters = function () use ($guest): array {
    return Notification::sent($guest, Notice::class)->map(fn (Notice $n): string => $n->subject)->all();
};
// Moves a row in time instead of waiting: as if so many days had passed.
$pass = function (int $id, float $days) use ($day): void {
    $seconds = (int) ($days * $day);
    DB::table('fleetx_ends')->where('server_id', $id)->update(['ends_at' => DB::raw("ends_at - $seconds"), 'suspended_at' => DB::raw("suspended_at - $seconds"), 'suspends_at' => DB::raw("suspends_at - $seconds"), 'next_at' => time()]);
};

// The day itself, then the days of grace, as the clock would meet them.
$over = function (int $id) use ($pass): void {
    $pass($id, 10.01);
    Ends::run();
    $pass($id, 3);
};

foreach ([['GET', '/ends'], ['POST', '/ends'], ['POST', '/ends/remove']] as [$method, $url]) {
    is("no administrator, $method $url", 403, ask($guest, $method, $url, ['ids' => [$one]])[0]);
}
is('a day in the past', 400, $set([$one], ['ends_at' => time() - 5])[0]);
is('too much grace', 422, $set([$one], ['grace' => 400])[0]);
is('nothing was kept', 0, End::query()->whereIn('server_id', [$one, $two, $three])->count());

[$code, $body] = $set([$one, $two, $three]);
is('three dates', [200, 3], [$code, $body['set'] ?? null]);
is('the clock is not due', ['told' => 0, 'suspended' => 0, 'deleted' => 0, 'held' => 0], Ends::run());
is('no letter yet', [], $letters());
$said = Ends::said(Pterodactyl\Models\Server::query()->find($one));
is('the person is told the days', 3 * $day, $said['suspends_at'] - $said['ends_at']);
is('and of no deletion', null, $said['deletes_at']);

$pass($one, 4);
is('a letter before', 1, Ends::run()['told']);
is('one letter', ["$mark one ends on ".now()->setTimestamp($end($one)->ends_at)->locale('en')->isoFormat('LL')], $letters());
is('not twice', 0, Ends::run()['told']);
$pass($one, 6.5);
Ends::run();
is('the end: still running', [null, 2], [$stand->row($one)->status, count($letters())]);
$pass($one, 3);
is('after the grace it is suspended', 1, Ends::run()['suspended']);
is('suspended', ['suspended', 'suspended', true], [$stand->row($one)->status, $end($one)->status, $end($one)->ours]);
is('the last letter', "$mark one is suspended", $letters()[count($letters()) - 1]);
is('nothing more by itself', null, $end($one)->next_at);
is('on record', true, DB::table('activity_logs')->where('event', 'admin:server.suspend')->exists());

// A later date brings it back.
[, $body] = $set([$one]);
is('renewed and back', [1, 1, null, 'waiting'], [$body['set'], $body['brought_back'], $stand->row($one)->status, $end($one)->status]);

// Somebody else's suspension is not lifted by renewing.
$over($three);
Ends::run();
is('suspended before: not ours', ['suspended', false], [$end($three)->status, $end($three)->ours]);
$set([$three]);
is('renewing leaves their suspension', 'suspended', $stand->row($three)->status);

// Lifted by hand: nothing happens again.
$over($two);
Ends::run();
DB::table('servers')->where('id', $two)->update(['status' => null]);
DB::table('fleetx_ends')->where('server_id', $two)->update(['next_at' => time(), 'delete_after' => 1]);
Ends::run();
is('lifted by hand stays lifted', ['lifted', null, null], [$end($two)->status, $end($two)->delete_after, $stand->row($two)->status]);

// Deletion: one server, its name typed.
is('not for many', 400, $set([$one, $two], ['delete_after' => 5, 'typed' => "$mark one"])[0]);
is('not without the name', 400, $set([$one], ['delete_after' => 5])[0]);
is('not with another name', 400, $set([$one], ['delete_after' => 5, 'typed' => "$mark two"])[0]);
is('with its name', 200, $set([$one], ['delete_after' => 5, 'typed' => "$mark one"])[0]);
$pass($one, 30);
Ends::run();
is('a clock that stood still writes first', [null, 'waiting', "$mark one has ended"], [$stand->row($one)->status, $end($one)->status, $letters()[count($letters()) - 1]]);
is('and gives the days of grace anew', 3, (int) round(($end($one)->suspendsAt() - time()) / $day));
Ends::run();
is('not a day sooner', null, $stand->row($one)->status);
$pass($one, 3.1);
Ends::run();
is('then it suspends', ['suspended', 1], [$stand->row($one)->status, DB::table('servers')->where('id', $one)->count()]);
Ends::run();
is('and waits the days it promised', 1, DB::table('servers')->where('id', $one)->count());
$pass($one, 5.1);
is('then deletes', [1, 0, null], [Ends::run()['deleted'], DB::table('servers')->where('id', $one)->count(), $end($one)]);
is('and says so', "$mark one has been deleted", $letters()[count($letters()) - 1]);

// The right is asked again when it runs.
$set([$three], [], $b);
DB::table('users')->where('id', $b->id)->update(['root_admin' => 0]);
DB::table('servers')->where('id', $three)->update(['status' => null]);
$over($three);
is('held without the right', [1, 0], [Ends::run()['held'], (int) ($stand->row($three)->status === 'suspended')]);
is('and says why', 'no_right', $end($three)->held);
DB::table('users')->where('id', $b->id)->update(['root_admin' => 1]);
DB::table('fleetx_ends')->where('server_id', $three)->update(['next_at' => time()]);
is('with the right back it goes on', 1, Ends::run()['suspended']);
[$code, $body] = ask($a, 'GET', '/ends');
is('the list', true, $code === 200 && in_array($three, array_column($body['ends'], 'server'), true));
[$code, $body] = ask($a, 'POST', '/ends/remove', ['ids' => [$three]]);
is('removing brings ours back', [1, 1, null], [$body['removed'], $body['brought_back'], $stand->row($three)->status]);

// Shop's servers stay Shop's.
if (! Schema::hasTable('shop_orders')) {
    Schema::create('shop_orders', function ($table): void {
        $table->id();
        $table->unsignedInteger('server_id')->nullable();
        $table->string('status', 10);
    });
    register_shutdown_function(fn () => Schema::dropIfExists('shop_orders'));
    $sold = $stand->server("$mark sold", [], ['state' => 'offline']);
    $set([$sold]);
    DB::table('shop_orders')->insert(['server_id' => $sold, 'status' => 'active']);
    $pass($sold, 20);
    Ends::run();
    is('sold since: left to Shop', [null, 'shop'], [$stand->row($sold)->status, $end($sold)->held]);
    [, $body] = $set([$sold, $two]);
    is('no date for a sold one', [1, 'shop'], [$body['set'], $body['skipped'][0]['reason'] ?? null]);
    $plan = $stand->plan($a, 'delete', [], [$sold]);
    is('nor deleted by a plan', 'blocked shop', $stand->ends($plan['id'])[$sold]);
    DB::table('shop_orders')->where('server_id', $sold)->delete();
} else {
    echo "Shop is installed here: its servers were not tried\n";
}

// What the list says, from the first day to the last.
$told = $stand->server("$mark told", [], ['state' => 'offline']);
$set([$told], ['delete_after' => 5, 'typed' => "$mark told"]);
$says = function () use ($a, $told): array {
    $row = array_values(array_filter(ask($a, 'GET', '/ends')[1]['ends'], fn (array $one): bool => $one['server'] === $told))[0];

    return [$row['state'], $row['told_at'] !== null];
};
is('says: runs', ['runs', false], $says());
$pass($told, 4);
Ends::run();
is('says: a letter went out', ['told', true], $says());
$pass($told, 6.01);
Ends::run();
is('says: in grace', ['grace', true], $says());
$pass($told, 3);
Ends::run();
is('says: will be deleted', ['deleting', true], $says());
$end($told)->forceFill(['delete_after' => null])->save();
is('says: suspended', ['suspended', true], $says());
$set([$told]);
is('says: renewed, no letter yet', ['runs', false], $says());

// What a person did in between counts more than the clock.
$toggle = fn (int $id, string $way) => app(Pterodactyl\Contracts\Servers\TogglesServerSuspension::class)->toggle(Pterodactyl\Models\Server::query()->findOrFail($id), $way);
$due = function (string $name, array $more = [], int $node = 0) use ($stand, $set, $mark, $pass): int {
    $id = $stand->server("$mark $name", [], ['state' => 'offline'], 1, $node);
    $set([$id], $more);
    $pass($id, 10.01);
    Ends::run();
    $pass($id, 3);
    Ends::run();

    return $id;
};
$hand = $due('hand', ['delete_after' => 5, 'typed' => "$mark hand"]);
is('by the clock', ['suspended', true], [$end($hand)->status, $end($hand)->ours]);
$toggle($hand, 'unsuspend');
is('lifted by hand is seen at once', ['lifted', false, null, null], [$end($hand)->status, $end($hand)->ours, $end($hand)->delete_after, $end($hand)->next_at]);
$toggle($hand, 'suspend');
$pass($hand, 30);
Ends::run();
is('suspended again by a person: never deleted', 1, DB::table('servers')->where('id', $hand)->count());
[, $body] = $set([$hand]);
is('and renewing does not lift it', [0, 'suspended'], [$body['brought_back'], $stand->row($hand)->status]);

// Another owner gets letters and time of their own.
$given = $due('given', ['delete_after' => 5, 'typed' => "$mark given"]);
is('suspended', 'suspended', $end($given)->status);
DB::table('servers')->where('id', $given)->update(['owner_id' => $b->id]);
$pass($given, 5.1);
is('a new owner is written to first', ['told' => 1, 'suspended' => 0, 'deleted' => 0, 'held' => 0], Ends::run());
is('and has the days', [1, 5, 1], [DB::table('servers')->where('id', $given)->count(), (int) round(($end($given)->deletesAt() - time()) / $day), Notification::sent($b, Notice::class)->count()]);
$new = $stand->server("$mark over", [], ['state' => 'offline']);
$set([$new]);
$pass($new, 10.01);
Ends::run();
DB::table('servers')->where('id', $new)->update(['owner_id' => $b->id]);
$pass($new, 3);
is('also in the days of grace', [1, null], [Ends::run()['told'], $stand->row($new)->status]);

// The letter that announces the deletion cannot be sent.
$mail = $due('mail', ['delete_after' => 5, 'typed' => "$mark mail"]);
$said = Notification::sent($guest, Notice::class)->last();
is('the letter knows what it holds', $mail, $said->deletes);
$said->failed(new RuntimeException('no mail'));
$pass($mail, 0);
DB::table('fleetx_ends')->where('server_id', $mail)->update(['next_at' => null]);
Ends::run();
is('nothing is deleted without its letter', ['mail', 1], [$end($mail)->held, DB::table('servers')->where('id', $mail)->count()]);
[, $body] = $set([$mail]);
is('and it can be renewed', [1, null], [$body['brought_back'], $end($mail)->held]);

// The number of a server alone says nothing.
$same = $stand->server("$mark same", [], ['state' => 'offline']);
$set([$same]);
$pass($same, 60);
DB::table('fleetx_ends')->where('server_id', $same)->update(['server_uuid' => (string) Illuminate\Support\Str::uuid()]);
Ends::run();
is('another server with an old number', [null, null], [$end($same), $stand->row($same)->status]);

// One of many whose node is silent.
$far = $due('far');
$near = $due('near', [], 1);
is('both suspended', ['suspended', 'suspended'], [$stand->row($far)->status, $stand->row($near)->status]);
$stand->down(0);
[$code, $body] = $set([$far, $near]);
is('the others get their date', [200, 1, 'failed', 'suspended'], [$code, $body['set'] ?? null, $body['skipped'][0]['reason'] ?? null, $stand->row($far)->status]);
$stand->down();

// A plan made before the server changed hands does not delete it.
$plan = $stand->plan($a, 'delete', [], [$new]);
DB::table('servers')->where('id', $new)->update(['owner_id' => $guest->id]);
$stand->begin($plan['id'], null, ['sure' => 1]);
$stand->work($plan['id']);
is('changed since', 'failed changed', $stand->ends($plan['id'])[$new]);

// A server that is gone takes its date along.
$gone = $stand->server("$mark gone", [], ['state' => 'offline']);
$set([$gone]);
DB::table('allocations')->where('server_id', $gone)->update(['server_id' => null]);
DB::table('servers')->where('id', $gone)->delete();
DB::table('fleetx_ends')->where('server_id', $gone)->update(['next_at' => time()]);
Ends::run();
is('no row is left', null, $end($gone));

End::query()->whereIn('server_id', [$one, $two, $three])->delete();
done();
