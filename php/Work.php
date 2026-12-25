<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;
use Throwable;

/** Begins, holds, goes on and stops. The doing itself is in Worker. */
final class Work
{
    /** A plan older than this no longer says what is so. */
    public const int OLD = 3600;

    /** Seconds after which a piece of work that nobody turned to is picked up again: its job died, or the queue was emptied. */
    private const int LOST = 60;

    /** @param array{per_node: int, pause_on_fail: bool, wait: int, tell: bool, sure?: int|null} $asked */
    public static function begin(Run $run, User $user, array $asked): Run
    {
        abort_unless(Kind::may($user, $run->kind), 403);

        // One beginning at a time on the whole panel, so that two plans for the same server cannot both begin.
        $run = Lock::hold('begin', function () use ($run, $user, $asked): Run {
            $run->refresh();
            if ($run->status !== 'draft') {
                // Pressed twice: the first time counts.
                return $run;
            }
            throw_if($run->created_at->lt(now()->subSeconds(self::OLD)), Refused::class, 'old_plan');
            $waiting = $run->steps()->where('status', 'waiting')->pluck('server_id')->all();
            $taken = [];
            foreach (array_chunk($waiting, 1000) as $some) {
                $taken += Planner::busy($some, $run->id);
            }
            throw_if(in_array($run->kind, Kind::SURE, true) && ($asked['sure'] ?? null) !== count($waiting), Refused::class, 'not_sure');
            // Somebody else was quicker: that is a new plan, which has to be looked at.
            throw_if($taken !== [], Refused::class, 'taken', ['count' => count($taken), 'name' => reset($taken)['by'] ?? '']);
            throw_if($waiting === [], Refused::class, 'nothing');

            return DB::transaction(function () use ($run, $user, $asked): Run {
                $begin = $asked['wait'] > 0 ? time() + $asked['wait'] * 60 : null;
                $run->forceFill([
                    'status' => 'running', 'actor_id' => $user->id, 'actor_name' => $user->username, 'per_node' => $asked['per_node'], 'pause_on_fail' => $asked['pause_on_fail'],
                    'started_at' => now(), 'begin_at' => $begin, 'next_at' => $begin ?? time(), 'turn' => 1,
                ])->save();

                return $run;
            });
        }, 10);
        if (! $run->wasChanged('status')) {
            return $run;
        }
        if ($asked['tell']) {
            Tell::owners($run, $user);
        }
        self::note('begin', $run);
        Turn::send($run, max(0, ($run->begin_at ?? 0) - time()));

        return $run;
    }

    public static function steer(Run $run, User $user, string $what): Run
    {
        // Holding and stopping keep things as they are: who may see the page may do that. Going on needs the right for the thing itself.
        abort_unless($what === 'go' ? Kind::may($user, $run->kind) : $user->can('admin:servers.update'), 403);
        // Written with a condition, so that it is true for exactly one of two people who press at the same time.
        $query = Run::query()->whereKey($run->id);
        $done = match ($what) {
            'pause' => $query->where('status', 'running')->update(['status' => 'paused', 'reason' => 'by_hand']),
            'go' => $query->where('status', 'paused')->update(['status' => 'running', 'reason' => null, 'actor_id' => $user->id, 'actor_name' => $user->username, 'away' => null, 'turn' => DB::raw('turn + 1'), 'next_at' => time()]),
            'stop' => $query->whereIn('status', ['running', 'paused'])->update(['status' => 'stopping', 'reason' => null, 'turn' => DB::raw('turn + 1'), 'next_at' => time()]),
        };
        $run->refresh();
        if ($done > 0) {
            if ($what === 'stop') {
                // What waits is left as it is. What has begun is seen to its end.
                $run->steps()->where('status', 'waiting')->update(['status' => 'left', 'reason' => 'stopped', 'ended_at' => time()]);
            }
            self::note($what, $run);
            if ($what !== 'pause') {
                Turn::send($run);
            }
        }

        return $run;
    }

    /** Asked by the scheduler every minute: one query, no node. */
    public static function waits(): bool
    {
        try {
            return Run::query()->where('next_at', '<', self::lost())->exists();
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    /** Goes on with what lost its job. */
    public static function wake(): void
    {
        foreach (Run::query()->where('next_at', '<', self::lost())->get() as $run) {
            Run::query()->whereKey($run->id)->update(['turn' => DB::raw('turn + 1'), 'next_at' => time()]);
            Turn::send($run->refresh());
            // A panel without a queue: a part of each minute is ours.
            for ($until = time() + 20; config('queue.default') === 'sync' && time() < $until && ($wait = app(Worker::class)->turn($run)) !== null;) {
                sleep(min(5, max(1, $wait)));
            }
        }
    }

    private static function lost(): int
    {
        return config('queue.default') === 'sync' ? time() + 1 : time() - self::LOST;
    }

    public static function tidy(): void
    {
        Run::query()->where('status', 'draft')->where('created_at', '<', now()->subDay())->delete();
        Run::query()->whereIn('status', ['done', 'stopped'])->where('finished_at', '<', now()->subYear())->delete();
    }

    private static function note(string $what, Run $run): void
    {
        Activity::event("admin:fleet.$what")->property('kind', $run->kind)->property('count', $run->sums['can'])->property('run', $run->id)->log();
    }
}
