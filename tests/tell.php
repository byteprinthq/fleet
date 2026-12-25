<?php

// "Tell the owners": who sees the note, in which language, how often, and that no mail is sent. Needs the extension News.
declare(strict_types=1);

require __DIR__.'/stand.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use News\Feed;
use News\Models\Note;
use Pterodactyl\Models\User;

if (! Fleet\Tell::can()) {
    echo "News is not installed here\n";
    exit(1);
}
$sent = 0;
// Whatever goes out as a message or a mail is counted, and nothing is really sent: this panel writes mail to its log.
Event::listen([Illuminate\Notifications\Events\NotificationSending::class, Illuminate\Mail\Events\MessageSending::class], function () use (&$sent): void {
    $sent++;
});

$stand = new Stand;
[$a, $owner, $helper] = [$stand->a, $stand->guest, $stand->b];
// The second person is no administrator here: somebody who may use a server of another.
DB::table('users')->where('id', $helper->id)->update(['root_admin' => 0, 'language' => 'ar']);
DB::table('users')->where('id', $owner->id)->update(['language' => 'de']);
[$helper, $owner] = [User::findOrFail($helper->id), User::findOrFail($owner->id)];
$mark = $stand->mark;
$one = $stand->server("$mark <img src=x onerror=alert(1)> **bold** [a](http://x)");
$two = $stand->server("$mark two");
DB::table('subusers')->insert(['user_id' => $helper->id, 'server_id' => $one, 'permissions' => '["control.console"]', 'created_at' => now(), 'updated_at' => now()]);

$seen = fn (User $user, string $language): array => array_values(array_filter((new Feed($user, $language))->now()['notes'], fn (array $note): bool => in_array($note['id'], Note::query()->where('author_id', $a->id)->pluck('id')->all(), true)));
$notes = fn (int $run): array => (array) Fleet\Run::findOrFail($run)->news;
$mails = fn (): array => [DB::table('newsx_letters')->whereIn('note_id', Note::query()->where('author_id', $a->id)->select('id'))->count(), Note::query()->where('author_id', $a->id)->where('mail', true)->count()];

$plan = $stand->plan($a, 'suspend', [], [$one, $two]);
[$code, $said] = $stand->begin($plan['id'], null, ['tell' => true, 'wait' => 60]);
is('the work begins', [200, null], [$code, $code === 200 ? null : $said]);
is('one note for the plan', 1, count($notes($plan['id'])));
is('the owner sees it once, with both servers, in German', [1, 2, trans('ext-fleet::news.title.suspend', [], 'de')], [count($seen($owner, 'de')), count($seen($owner, 'de')[0]['servers'] ?? []), $seen($owner, 'de')[0]['title'] ?? null]);
is('somebody with rights on one server sees it for that one, in Arabic', [1, 1, trans('ext-fleet::news.title.suspend', [], 'ar')], [count($seen($helper, 'ar')), count($seen($helper, 'ar')[0]['servers'] ?? []), $seen($helper, 'ar')[0]['title'] ?? null]);
is('no name of a server is in the note', false, str_contains(json_encode(Note::findOrFail($notes($plan['id'])[0])->texts), $mark));
(new News\Letters)->run();
is('no letter is written', [0, 0], $mails());
is('no message and no mail goes out', 0, $sent);
is('the page says they were told', true, $stand->run($plan['id'])['told']);

// Called off before it began.
ask($a, 'POST', "/runs/{$plan['id']}/stop");
$stand->work($plan['id']);
News\Desk::changed();
is('called off before it began: the note is gone', [[], [], false], [$seen($owner, 'de'), $seen($helper, 'ar'), (bool) Note::findOrFail($notes($plan['id'])[0])->published]);

// Work that happened keeps its note in the history, but not at the servers.
$plan = $stand->plan($a, 'suspend', [], [$one, $two]);
$stand->begin($plan['id'], null, ['tell' => true]);
$stand->work($plan['id']);
News\Desk::changed();
is('over: nothing at the servers, the note stays', [[], true], [$seen($owner, 'de'), (bool) Note::findOrFail($notes($plan['id'])[0])->published]);

// More than News takes at once.
$more = [];
foreach (range(1, 520) as $n) {
    $more[] = $stand->server("$mark many $n");
}
$plan = $stand->plan($a, 'suspend', [], $more);
$stand->begin($plan['id'], null, ['tell' => true, 'wait' => 60]);
is('520 servers: still one note', [1, 520], [count($notes($plan['id'])), count(Note::findOrFail($notes($plan['id'])[0] ?? 0)->targets)]);
is('and the owner reads it once', [1, 520], [count($seen($owner, 'de')), count($seen($owner, 'de')[0]['servers'] ?? [])]);
is('no message and no mail goes out', 0, $sent);
ask($a, 'POST', "/runs/{$plan['id']}/stop");
$stand->work($plan['id']);
DB::table('subusers')->where('user_id', $helper->id)->delete();

done();
