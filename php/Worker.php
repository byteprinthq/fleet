<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Models\User;
use Throwable;

/** One turn of a run: looks after what has begun, begins what may begin, and says when it wants to be asked again. */
final class Worker
{
    /** New things are begun for so many seconds, then others in the queue get their turn. */
    private const int SECONDS = 8;

    /** A node that does not answer is asked again after a minute, for ten minutes. */
    private const int AGAIN = 60;

    private const int GIVE_UP = 600;

    public function __construct(private readonly Doer $doer) {}

    /** @return int|null seconds until the next turn; null: none is needed */
    public function turn(Run $run): ?int
    {
        try {
            return Lock::hold("run-$run->id", fn (): ?int => $this->locked($run));
        } catch (Refused) {
            // Somebody is at it right now.
            return 5;
        }
    }

    private function locked(Run $run): ?int
    {
        $run->refresh();
        if (! $run->active()) {
            return null;
        }
        $language = app()->getLocale();
        try {
            // What had begun without an answer when the last turn was cut off. Nobody else is at it: we hold the lock.
            foreach ($run->steps()->where('status', 'running')->whereNull('sent_at')->get() as $step) {
                $this->guard($step, fn () => $this->doer->recover($run, $step));
            }
            $wait = $this->work($run);
        } finally {
            // The queue serves the whole panel with one process: nobody may stay signed in there.
            Auth::guard()->forgetUser();
            app()->setLocale($language);
        }
        $run->refresh();
        $run->forceFill(['next_at' => $wait === null ? null : time() + $wait])->save();

        return $wait;
    }

    private function work(Run $run): ?int
    {
        $until = microtime(true) + self::SECONDS;
        do {
            $this->watch($run);
            $begun = $this->begin($run, $until);
        } while ($begun && microtime(true) < $until);

        $run->refresh();
        $running = $run->steps()->where('status', 'running')->exists();
        $waiting = $run->steps()->where('status', 'waiting')->exists();
        if (! $running && ($run->status === 'stopping' || ! $waiting)) {
            return $this->finish($run);
        }
        if ($running) {
            return $begun ? 0 : ($run->kind === 'move' || $run->kind === 'reinstall' ? 5 : 3);
        }

        return match (true) {
            $run->status !== 'running' => null,
            $run->begin_at !== null && $run->begin_at > time() => $run->begin_at - time(),
            $begun || ($run->away ?? []) === [] => 0,
            default => max(1, min(array_column($run->away, 'next')) - time()),
        };
    }

    private function finish(Run $run): null
    {
        $run->forceFill(['status' => $run->status === 'stopping' ? 'stopped' : 'done', 'reason' => null, 'finished_at' => now(), 'away' => null])->save();
        Tell::over($run);

        return null;
    }

    private function watch(Run $run): void
    {
        foreach ($run->steps()->where('status', 'running')->whereNotNull('sent_at')->orderBy('id')->get() as $step) {
            // A server that has moved is started again in the name of whoever let it move.
            ($actor = User::query()->find($step->actor_id)) === null ? Auth::guard()->forgetUser() : Auth::guard()->setUser($actor);
            $this->guard($step, fn () => $this->doer->see($run, $step));
            $this->after($run, $step);
        }
    }

    /** Begins as much as may run at once. True when there may be more to begin at once. */
    private function begin(Run $run, float $until): bool
    {
        $begun = false;
        while (microtime(true) < $until) {
            // Asked anew each time: whoever presses "Pause" does not wait until a turn is over.
            $run->refresh();
            if ($run->status !== 'running' || ($run->begin_at !== null && $run->begin_at > time()) || ! $step = $this->next($run)) {
                return false;
            }
            $actor = User::query()->find($run->actor_id);
            if (! Kind::may($actor, $run->kind)) {
                // The rights are gone. Nothing more happens until somebody who has them goes on.
                Run::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'paused', 'reason' => 'no_right']);

                return false;
            }
            Auth::guard()->setUser($actor);
            app()->setLocale($actor->language);
            // Taken only if it still waits: "Stop" may have come in between.
            if ($run->steps()->whereKey($step->id)->where('status', 'waiting')->update(['status' => 'running', 'begun_at' => time(), 'actor_id' => $actor->id]) === 0) {
                continue;
            }
            $step->refresh();
            $this->guard($step, fn () => $this->doer->begin($run, $step));
            $this->after($run, $step);
            $begun = true;
        }

        return $begun;
    }

    /** The first that has a free place on every node it needs. */
    private function next(Run $run): ?Step
    {
        $slow = in_array($run->kind, Kind::SLOW, true);
        $busy = [];
        if ($slow) {
            foreach ($run->steps()->where('status', 'running')->get(['node_id', 'to_node_id', 'facts']) as $one) {
                if ($one->facts['quiet'] ?? false) {
                    continue;
                }
                $busy[$one->node_id] = ($busy[$one->node_id] ?? 0) + 1;
                $one->to_node_id === null ?: $busy[$one->to_node_id] = ($busy[$one->to_node_id] ?? 0) + 1;
            }
        }
        $free = fn (?int $node): bool => $node === null || (($busy[$node] ?? 0) < $run->per_node && ($run->away[$node]['next'] ?? 0) <= time());
        $first = null;
        // One question for each pair of nodes instead of thousands of rows.
        foreach (DB::table('fleetx_steps')->where('run_id', $run->id)->where('status', 'waiting')->selectRaw('node_id, to_node_id, min(weight) as weight')->groupBy('node_id', 'to_node_id')->get() as $pair) {
            if ($free($pair->node_id) && $free($pair->to_node_id) && ($first === null || $pair->weight < $first->weight)) {
                $first = $pair;
            }
        }

        return $first === null ? null : $run->steps()->where('status', 'waiting')->where('node_id', $first->node_id)->where('to_node_id', $first->to_node_id)->orderBy('weight')->first();
    }

    /** One server that goes wrong never holds up the others. */
    private function guard(Step $step, callable $work): void
    {
        try {
            $work();
        } catch (Away $away) {
            $step->facts = [...($step->facts ?? []), 'away' => $away->node];
        } catch (Throwable $trouble) {
            report($trouble);
            $step->end('failed', 'fault');
        }
    }

    private function after(Run $run, Step $step): void
    {
        if (isset($step->facts['away']) && $step->status === 'running') {
            $this->away($run, $step, $step->facts['away']);

            return;
        }
        if ($step->status === 'done' && isset($run->away[$step->node_id])) {
            $run->forceFill(['away' => array_diff_key($run->away, [$step->node_id => 0]) ?: null])->save();
        }
        if ($step->status === 'failed' && $run->pause_on_fail) {
            Run::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'paused', 'reason' => 'failed']);
        }
    }

    /** The node did not answer. The server goes back into the row, and the node is left alone for a while; the others go on. */
    private function away(Run $run, Step $step, int $node): void
    {
        $facts = array_diff_key($step->facts, ['away' => 0]) ?: null;
        if ($step->sent_at !== null) {
            // It was said already; only the look at it failed. Asked again in the next turn.
            $step->forceFill(['facts' => $facts])->save();

            return;
        }
        $since = $run->away[$node]['since'] ?? time();
        $step->forceFill(['status' => 'waiting', 'phase' => null, 'begun_at' => null, 'facts' => $facts])->save();
        // While it was held, somebody may have pressed "Stop".
        if (Run::query()->whereKey($run->id)->where('status', 'stopping')->exists()) {
            $step->end('left', 'stopped');
        }
        $run->forceFill(['away' => [$node => ['since' => $since, 'next' => time() + self::AGAIN]] + ($run->away ?? [])])->save();
        if (time() - $since >= self::GIVE_UP) {
            $gone = $run->steps()->where('status', 'waiting')->where(fn ($query) => $query->where('node_id', $node)->orWhere('to_node_id', $node))->update(['status' => 'failed', 'reason' => 'node_away', 'ended_at' => time()]);
            $run->forceFill(['away' => array_diff_key($run->away, [$node => 0]) ?: null])->save();
            if ($gone > 0 && $run->pause_on_fail) {
                Run::query()->whereKey($run->id)->where('status', 'running')->update(['status' => 'paused', 'reason' => 'failed']);
            }
        }
    }
}
