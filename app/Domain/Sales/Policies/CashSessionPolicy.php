<?php

declare(strict_types=1);

namespace App\Domain\Sales\Policies;

use App\Domain\Sales\Models\CashSession;
use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * BR-03 / BR-21 / C14 / DEC-08: autorización de sesiones de caja.
 */
class CashSessionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SalesView->value)
            || $user->hasPermission(PermissionKey::PosCloseAny->value)
            || $user->hasPermission(PermissionKey::PosSell->value)
            || $user->hasPermission(PermissionKey::PosCloseOwn->value);
    }

    public function view(User $user, CashSession $cashSession): bool
    {
        if (
            $user->hasPermission(PermissionKey::SalesView->value)
            || $user->hasPermission(PermissionKey::PosCloseAny->value)
        ) {
            return true;
        }

        return $cashSession->user_id === $user->id
            && ($user->hasPermission(PermissionKey::PosSell->value)
                || $user->hasPermission(PermissionKey::PosCloseOwn->value));
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function close(User $user, CashSession $cashSession): bool
    {
        if ($user->hasPermission(PermissionKey::PosCloseAny->value)) {
            return true;
        }

        return $cashSession->user_id === $user->id
            && $user->hasPermission(PermissionKey::PosCloseOwn->value);
    }
}
