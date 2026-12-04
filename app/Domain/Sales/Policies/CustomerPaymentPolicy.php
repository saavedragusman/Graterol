<?php

declare(strict_types=1);

namespace App\Domain\Sales\Policies;

use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * BR-34 / BR-35 / C14 / DEC-04 (A): autorización de cuentas por cobrar y abonos en oficina.
 */
class CustomerPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::ReceivablesView->value)
            || $user->hasPermission(PermissionKey::ReceivablesCollect->value);
    }

    public function view(User $user, CustomerPayment $customerPayment): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionKey::ReceivablesCollect->value);
    }

    public function void(User $user, CustomerPayment $customerPayment): bool
    {
        return $user->hasPermission(PermissionKey::SalesVoid->value);
    }
}
