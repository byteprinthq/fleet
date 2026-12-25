<?php

declare(strict_types=1);

namespace Fleet;

use Illuminate\Support\Facades\DB;

/** Lives in the database connection: when a process dies in the middle, the lock is free again at once. */
final class Lock
{
    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public static function hold(string $name, callable $work, int $seconds = 0): mixed
    {
        // Names are shared by all databases of a database server, and are at most 64 characters long.
        $name = 'fleetx-'.substr(sha1((string) DB::connection()->getDatabaseName()), 0, 12)."-$name";
        $got = DB::selectOne('select get_lock(?, ?) as got', [$name, $seconds], false);
        throw_if((int) ($got->got ?? 0) !== 1, Refused::class, 'busy');
        try {
            return $work();
        } finally {
            DB::selectOne('select release_lock(?) as done', [$name], false);
        }
    }
}
