<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One piece of work on many servers: first a plan ("draft"), then what became of it. */
final class Run extends Model
{
    public const array ACTIVE = ['running', 'paused', 'stopping'];

    protected $table = 'fleetx_runs';

    protected $guarded = [];

    protected $casts = [
        'input' => 'array', 'sums' => 'array', 'news' => 'array', 'away' => 'array', 'pause_on_fail' => 'boolean', 'per_node' => 'integer', 'turn' => 'integer',
        'begin_at' => 'integer', 'next_at' => 'integer', 'undo_of' => 'integer', 'again_of' => 'integer', 'user_id' => 'integer', 'actor_id' => 'integer',
        'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];

    /** @return HasMany<Step, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(Step::class);
    }

    public function active(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
