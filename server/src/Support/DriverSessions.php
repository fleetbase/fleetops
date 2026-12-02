<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Models\User;
use Fleetbase\Support\TokenRevocation;

/**
 * Ends a driver's app sessions, remembering why, so the app that is refused next can tell
 * the driver what happened (the 401's `code`: password_changed, account_deactivated, ...).
 */
class DriverSessions
{
    public const PASSWORD_CHANGED          = 'password_changed';
    public const REMOVED_FROM_ORGANIZATION = 'removed_from_organization';
    public const ACCOUNT_DELETED           = 'account_deleted';
    public const ACCOUNT_DEACTIVATED       = 'account_deactivated';

    /**
     * Delete every token of the user (but one, when named), remembering the reason.
     */
    public static function revoke(User $user, string $reason, ?int $exceptTokenId = null): void
    {
        if (class_exists(TokenRevocation::class)) {
            TokenRevocation::revokeAll($user, $reason, $exceptTokenId);

            return;
        }

        // An older core without reasons: the sessions end all the same.
        // Unreachable with the core this package requires, which has TokenRevocation.
        // @codeCoverageIgnoreStart
        $query = $user->tokens();
        if ($exceptTokenId !== null) {
            $query->where('id', '!=', $exceptTokenId);
        }
        $query->delete();
        // @codeCoverageIgnoreEnd
    }
}
