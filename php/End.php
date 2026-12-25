<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Eloquent\Model;

/**
 * The end date of one server.
 *
 * @property int $server_id
 * @property int $ends_at
 * @property int $grace
 * @property list<int> $remind
 * @property int|null $delete_after
 * @property int $set_by
 * @property string $set_by_name
 * @property string $status waiting, suspended, or lifted when somebody else lifted the suspension
 * @property string|null $held why nothing happens: no_right, shop or mail
 * @property list<string>|null $told
 * @property int|null $suspended_at
 * @property bool $ours
 * @property int|null $next_at
 * @property int|null $suspends_at later than the date and the grace say, because the letter went out late
 * @property int|null $told_to the owner who got the letters
 * @property string|null $server_uuid
 * @property int|null $told_at when the last letter went out
 */
final class End extends Model
{
    public const int DAY = 86_400;

    protected $table = 'fleetx_ends';

    protected $primaryKey = 'server_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = ['server_id' => 'integer', 'ends_at' => 'integer', 'grace' => 'integer', 'remind' => 'array', 'delete_after' => 'integer', 'set_by' => 'integer', 'told' => 'array', 'suspended_at' => 'integer', 'ours' => 'boolean', 'next_at' => 'integer', 'suspends_at' => 'integer', 'told_to' => 'integer', 'told_at' => 'integer'];

    public function suspendsAt(): int
    {
        return $this->suspends_at ?? $this->ends_at + $this->grace * self::DAY;
    }

    /** What the list says about it: lifted, deleting, suspended, grace, told or runs. */
    public function state(): string
    {
        return match (true) {
            $this->status === 'lifted' => 'lifted',
            $this->status === 'suspended' => $this->delete_after === null ? 'suspended' : 'deleting',
            time() >= $this->ends_at => 'grace',
            $this->told_at !== null => 'told',
            default => 'runs',
        };
    }

    /** Null as long as no deletion was chosen. Before the suspension it is the earliest it can be. */
    public function deletesAt(): ?int
    {
        return $this->delete_after === null ? null : ($this->suspended_at ?? $this->suspendsAt()) + $this->delete_after * self::DAY;
    }
}
