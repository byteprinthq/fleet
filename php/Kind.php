<?php

declare(strict_types=1);

namespace Fleet;

use Pterodactyl\Enum\Permissions;
use Pterodactyl\Models\User;

/** What can be done with many servers, and which of the panel's rights each needs. */
final class Kind
{
    public const array POWER = ['start', 'stop', 'restart', 'kill'];

    public const array ALL = [...self::POWER, 'move', 'limits', 'suspend', 'unsuspend', 'reinstall', 'owner'];

    /** These can be taken back. */
    public const array BACK = ['limits', 'owner'];

    /** These take their time after the node said yes, so only a few go at once on a node. */
    public const array SLOW = [...self::POWER, 'move', 'reinstall'];

    /** @return list<string> */
    public static function rights(string $kind): array
    {
        return array_map(fn (Permissions $one): string => $one->value, [
            Permissions::AdminServersRead, Permissions::AdminServersUpdate,
            ...match ($kind) {
                'move' => [Permissions::AdminNodesRead, Permissions::AdminAllocationsRead],
                'owner' => [Permissions::AdminUsersRead],
                default => [],
            },
        ]);
    }

    /** The door to this page is open to root administrators only, so that is asked as well: also when the work goes on without them. */
    public static function may(?User $user, string $kind): bool
    {
        return $user instanceof User && $user->root_admin && $user->can(self::rights($kind));
    }
}
