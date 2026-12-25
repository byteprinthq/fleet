<?php

declare(strict_types=1);

namespace Fleet;

use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Throwable;

/** Tells the owners through the extension News, where that is there. Without it nothing is sent. */
final class Tell
{
    private const int MOST = 500;

    public static function can(): bool
    {
        try {
            return class_exists(\News\Desk::class) && app(ExtensionRepository::class)->enabled()->has('news');
        } catch (Throwable) {
            return false;
        }
    }

    /** One note on the servers that are touched. Their people see it in the panel; no letters are sent. */
    public static function owners(Run $run, User $author): void
    {
        if (! self::can()) {
            return;
        }
        try {
            $texts = [];
            foreach (\News\Words::LANGUAGES as $language) {
                $say = fn (string $key): string => (string) trans("ext-fleet::news.$key", [], $language);
                $texts[$language] = ['title' => $say("title.$run->kind"), 'text' => $say("text.$run->kind")];
            }
            $begin = $run->begin_at ?? time();
            $ids = $run->steps()->where('status', 'waiting')->pluck('server_id')->all();
            $note = \News\Desk::save(new \News\Models\Note, [
                'published' => true, 'kind' => 'work', 'place' => 'servers', 'targets' => array_slice($ids, 0, self::MOST), 'main' => 'en', 'texts' => $texts, 'link' => null, 'signin' => false, 'status' => false, 'closable' => true,
                'pinned' => false, 'mail' => false, 'starts_at' => now()->setTimestamp($begin)->toIso8601String(), 'ends_at' => now()->setTimestamp($begin)->addDay()->toIso8601String(),
                'ahead' => 24, 'repeat' => 'none', 'repeat_until' => null, 'zone' => (string) config('app.timezone', 'UTC'),
            ], $author);
            // One note for the whole plan: two would tell whoever has servers in both the same thing twice. News takes so many at once
            // as a person can choose by hand, so the rest is added here.
            if (count($ids) > self::MOST) {
                $note->forceFill(['targets' => $ids])->save();
                \News\Desk::changed();
            }
            $run->forceFill(['news' => [$note->id]])->save();
        } catch (Throwable $trouble) {
            // The work does not wait for a message.
            report($trouble);
            $run->forceFill(['news' => []])->save();
        }
    }

    /** The work is over, so the note is too. What was called off before it began is taken back: it never happened. */
    public static function over(Run $run): void
    {
        if (! self::can() || ($run->news ?? []) === []) {
            return;
        }
        $never = $run->begin_at !== null && $run->begin_at > time();
        rescue(function () use ($run, $never): void {
            // One by one: the times of News pass through its own cast, which a mass update would go round.
            foreach (\News\Models\Note::query()->whereKey($run->news)->get() as $note) {
                if ($note->ends_at === null || $note->ends_at->isFuture()) {
                    $note->forceFill(['ends_at' => now()] + ($never ? ['published' => false] : []))->save();
                }
            }
            \News\Desk::changed();
        });
    }
}
