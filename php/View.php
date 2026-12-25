<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Eloquent\Model;

/** Filters, sorting and grouping under a name. */
final class View extends Model
{
    protected $table = 'fleetx_views';

    protected $guarded = [];

    protected $casts = ['filter' => 'array', 'shared' => 'boolean', 'user_id' => 'integer'];
}
