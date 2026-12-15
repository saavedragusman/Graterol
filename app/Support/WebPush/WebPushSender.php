<?php

declare(strict_types=1);

namespace App\Support\WebPush;

use App\Domain\Settings\Models\PushSubscription;

interface WebPushSender
{
    /**
     * Envía una notificación push a las suscripciones indicadas.
     *
     * @param  iterable<PushSubscription>  $subscriptions
     * @param  array{title: string, body: string, url: string, tag?: string, icon?: string}  $payload
     * @return list<int> IDs de suscripciones vencidas (404/410) a eliminar.
     */
    public function send(iterable $subscriptions, array $payload): array;
}
