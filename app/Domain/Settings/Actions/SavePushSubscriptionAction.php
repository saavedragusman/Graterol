<?php

declare(strict_types=1);

namespace App\Domain\Settings\Actions;

use App\Domain\Settings\Models\PushSubscription;
use Illuminate\Support\Facades\DB;

/**
 * Registra o actualiza una suscripción Web Push para el usuario autenticado.
 * Si el mismo navegador ya estaba suscrito con otro usuario, reasigna el endpoint.
 */
class SavePushSubscriptionAction
{
    public function execute(
        int $userId,
        string $endpoint,
        string $publicKey,
        string $authToken,
        string $contentEncoding = 'aes128gcm',
        ?string $userAgent = null,
    ): PushSubscription {
        $hash = hash('sha256', $endpoint);

        return DB::transaction(function () use ($userId, $endpoint, $hash, $publicKey, $authToken, $contentEncoding, $userAgent): PushSubscription {
            return PushSubscription::updateOrCreate(
                ['endpoint_hash' => $hash],
                [
                    'user_id' => $userId,
                    'endpoint' => $endpoint,
                    'public_key' => $publicKey,
                    'auth_token' => $authToken,
                    'content_encoding' => $contentEncoding,
                    'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
                ],
            );
        });
    }
}
