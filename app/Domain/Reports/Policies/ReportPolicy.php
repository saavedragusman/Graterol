<?php

declare(strict_types=1);

namespace App\Domain\Reports\Policies;

use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * C14: los reportes gerenciales se autorizan solo con el permiso reports.view;
 * el cajero y el carnicero no los ven aunque tengan acceso al panel.
 */
class ReportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::ReportsView->value);
    }
}
