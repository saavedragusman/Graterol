<?php

declare(strict_types=1);

namespace App\Domain\Settings\Policies;

use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * BR-03 / C14: gestión de métodos de pago gobernada por settings.manage.
 */
class PaymentMethodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SettingsManage->value)
            || $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function view(User $user, PaymentMethod $paymentMethod): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SettingsManage->value);
    }

    public function update(User $user, PaymentMethod $paymentMethod): bool
    {
        return $user->hasPermission(PermissionKey::SettingsManage->value);
    }
}
