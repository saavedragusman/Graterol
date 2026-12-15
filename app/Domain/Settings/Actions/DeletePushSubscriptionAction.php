<?php

declare(strict_types=1);

namespace App\Domain\Settings\Actions;

use App\Domain\Settings\Models\PushSubscription;

/**
 * Elimina la suscripción Web Push del navegador si pertenece al usuario indicado.
 */
class DeletePushSubscriptionAction
{
    public function execute(int $userId, string $endpoint): void
    {
        PushSubscription::where('user_id', $userId)
            ->where('endpoint_hash', hash('sha256', $endpoint))
            ->delete();
    }
}
