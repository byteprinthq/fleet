<?php

declare(strict_types=1);

namespace Fleet;

/** Why something cannot be done to a server as it is now. Asked for the plan, and again right before it is done. */
final class Check
{
    /** These need nothing from the node. */
    private const array ALONE = ['owner'];

    /** @param string|null $live what the node says the server is doing; null: it did not answer */
    public static function state(string $kind, ?string $status, bool $moving, bool $maintenance, bool $skips, ?string $live): ?string
    {
        $power = in_array($kind, Kind::POWER, true);
        $heavy = $power || in_array($kind, ['move', 'suspend', 'unsuspend', 'reinstall'], true);

        return match (true) {
            $moving => 'moving',
            $heavy && $status === 'installing' => 'installing',
            $heavy && $status === 'restoring_backup' => 'restoring',
            ($power || $kind === 'move') && $status === 'install_failed' => 'install_failed',
            // A reinstallation would free it at its end.
            ($power || $kind === 'reinstall') && $status === 'suspended' => 'suspended',
            $kind === 'suspend' && $status === 'suspended' => 'is_suspended',
            $kind === 'unsuspend' && $status !== 'suspended' => 'not_suspended',
            ($power || $kind === 'reinstall') && $maintenance => 'maintenance',
            $kind === 'reinstall' && $skips && ! in_array($status, ['install_failed', 'reinstall_failed'], true) => 'no_script',
            ! in_array($kind, self::ALONE, true) && $live === null => 'node_away',
            $kind === 'start' && in_array($live, ['running', 'starting'], true) => 'is_running',
            in_array($kind, ['stop', 'kill', 'restart'], true) && ! in_array($live, ['running', 'starting', 'stopping'], true) => 'is_stopped',
            default => null,
        };
    }
}
