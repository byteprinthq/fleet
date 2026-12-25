<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A few seconds of work on one run, then the queue is free for others. It hands on to the next one like it. Only the newest chain goes on:
 * when a run is picked up anew, older jobs of it do nothing.
 */
final class Turn implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 55;

    public function __construct(public readonly int $run, public readonly int $turn) {}

    public static function send(Run $run, int $wait = 0): void
    {
        // Without a real queue the scheduler does the work, a minute at a time.
        if (config('queue.default') !== 'sync') {
            self::dispatch($run->id, $run->turn)->delay($wait > 0 ? now()->addSeconds($wait) : null);
        }
    }

    public function handle(Worker $worker): void
    {
        gc_collect_cycles();
        $run = Run::query()->find($this->run);
        if (! $run || $run->turn !== $this->turn || ($wait = $worker->turn($run)) === null) {
            return;
        }
        self::send($run, $wait);
    }
}
