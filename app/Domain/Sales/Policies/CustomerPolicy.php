<?php

declare(strict_types=1);

namespace App\Domain\Sales\Policies;

use App\Domain\Sales\Models\Customer;
use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * BR-03 / C14 / DEC-08: administración completa con customers.manage;
 * cajeros con pos.sell pueden consultar y dar de alta rápida en mostrador.
 */
class CustomerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::CustomersManage->value)
            || $user->hasPermission(PermissionKey::PosSell->value)
            || $user->hasPermission(PermissionKey::ReceivablesView->value)
            || $user->hasPermission(PermissionKey::ReceivablesCollect->value);
    }

    public function view(User $user, Customer $customer): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionKey::CustomersManage->value)
            || $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function update(User $user, Customer $customer): bool
    {
        return $user->hasPermission(PermissionKey::CustomersManage->value);
    }
}
