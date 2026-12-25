<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Database\Eloquent\Model;

final class Label extends Model
{
    /** Names of colours, each made from one of the theme's own. */
    public const array COLOURS = ['primary', 'success', 'warning', 'destructive', 'chart-1', 'chart-2', 'chart-3', 'chart-4', 'chart-5', 'plain'];

    protected $table = 'fleetx_labels';

    protected $guarded = [];
}
