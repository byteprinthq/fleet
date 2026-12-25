<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One server in a run. */
final class Step extends Model
{
    public $timestamps = false;

    protected $table = 'fleetx_steps';

    protected $guarded = [];

    protected $casts = [
        'facts' => 'array', 'before' => 'array', 'after' => 'array', 'notes' => 'array', 'server_id' => 'integer', 'node_id' => 'integer', 'to_node_id' => 'integer', 'run_id' => 'integer',
        'transfer_id' => 'integer', 'begun_at' => 'integer', 'sent_at' => 'integer', 'ended_at' => 'integer',
    ];

    /** @return BelongsTo<Run, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /** @param array<string, mixed>|null $facts */
    public function end(string $status, ?string $reason = null, ?array $facts = null, ?string $said = null): void
    {
        $this->forceFill([
            'status' => $status, 'reason' => $reason, 'phase' => null, 'ended_at' => time(),
            'facts' => $facts === null ? $this->facts : [...($this->facts ?? []), ...$facts],
            'said' => $said === null ? $this->said : mb_substr($said, 0, 300),
        ])->save();
    }
}
