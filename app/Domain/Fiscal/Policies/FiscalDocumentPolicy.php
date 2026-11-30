<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Policies;

use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Settings\PermissionKey;
use App\Models\User;

/**
 * C14: autorización para consultar o registrar documentos fiscales manuales.
 */
class FiscalDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission(PermissionKey::SalesView->value)
            || $user->hasPermission(PermissionKey::PosSell->value);
    }

    public function view(User $user, FiscalDocument $document): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission(PermissionKey::PosSell->value)
            || $user->hasPermission(PermissionKey::SalesView->value);
    }
}
