<?php

declare(strict_types=1);

namespace App\Domain\Sales\Policies;

use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * BR-03 / C14 / DEC-08 / DEC-09: autorización de ventas, anulaciones y devoluciones.
 */
class SalePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SalesView->value)
            || $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function view(User $user, Sale $sale): bool
    {
        if ($user->hasPermission(PermissionKey::SalesView->value)) {
            return true;
        }

        return $sale->user_id === $user->id
            && $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function void(User $user, Sale $sale): bool
    {
        return $user->hasPermission(PermissionKey::SalesVoid->value);
    }

    public function return(User $user, Sale $sale): bool
    {
        return $user->hasPermission(PermissionKey::SalesReturn->value);
    }

    public function sellOnCredit(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SalesCreditSell->value);
    }

    public function overrideCreditLimit(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SalesCreditOverride->value);
    }
}
