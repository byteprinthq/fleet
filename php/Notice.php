<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;
use Pterodactyl\Models\Server;
use Throwable;

/** A letter about an end date to the owner of the server, in their language. It carries its own words, so the queue needs none of ours. */
final class Notice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public string $subject, public string $html, public string $plain, public ?int $deletes = null) {}

    public static function send(Server $server, string $kind, End $end): void
    {
        $deletes = $kind === 'suspended' && $end->delete_after !== null ? $server->id : null;
        try {
            $owner = $server->user;
            $language = $owner->language ?: 'en';
            $day = fn (?int $at): string => $at === null ? '' : now()->setTimestamp($at)->setTimezone((string) config('app.timezone', 'UTC'))->locale($language)->isoFormat('LL');
            $names = ['server' => $server->name, 'name' => (string) ($owner->name_first ?: $owner->username), 'app' => (string) config('app.name'), 'ends' => $day($end->ends_at), 'suspends' => $day($end->suspendsAt()), 'deletes' => $day($end->deletesAt())];
            $say = fn (string $key): string => (string) trans("ext-fleet::mail.$key", $names, $language);
            $lines = [$say('hello'), $say("{$kind}_text")];
            if ($end->delete_after !== null && $kind !== 'deleted') {
                $lines[] = $say('will_delete');
            }
            $url = rtrim((string) config('app.url'), '/').($kind === 'deleted' ? '' : "/server/$server->uuidShort");
            $html = '<div dir="'.($language === 'ar' ? 'rtl' : 'ltr').'" style="font-family:sans-serif;line-height:1.6;text-align:start">'
                .implode('', array_map(fn (string $line): string => '<p>'.e($line).'</p>', $lines))
                .'<p><a href="'.e($url).'">'.e($say('open')).'</a></p><p>'.e((string) config('app.name')).'</p></div>';

            $owner->notify(new self($say("{$kind}_subject"), $html, implode("\n\n", [...$lines, $url, (string) config('app.name')]), $deletes));
        } catch (Throwable $trouble) {
            // A letter that cannot be made holds nothing up but a deletion.
            report($trouble);
            $deletes === null || Ends::unsent($deletes);
        }
    }

    /** Tried three times and not sent. A letter that announces a deletion holds the deletion. */
    public function failed(?Throwable $trouble = null): void
    {
        $this->deletes === null || Ends::unsent($this->deletes);
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)->subject($this->subject)->view(['html' => new HtmlString($this->html), 'raw' => $this->plain]);
    }
}
