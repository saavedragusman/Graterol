<?php

declare(strict_types=1);

namespace App\Support\WebPush;

use App\Domain\Settings\Models\PushSubscription;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Adaptador Web Push VAPID sobre minishlink/web-push (C7).
 */
class MinishlinkWebPushSender implements WebPushSender
{
    /**
     * @param  iterable<PushSubscription>  $subscriptions
     * @param  array{title: string, body: string, url: string, tag?: string, icon?: string}  $payload
     * @return list<int>
     */
    public function send(iterable $subscriptions, array $payload): array
    {
        $publicKey = config('services.webpush.vapid_public_key');
        $privateKey = config('services.webpush.vapid_private_key');
        $subject = config('services.webpush.vapid_subject');

        if (! is_string($publicKey) || $publicKey === '' || ! is_string($privateKey) || $privateKey === '') {
            return [];
        }

        $auth = [
            'VAPID' => [
                'subject' => is_string($subject) && $subject !== '' ? $subject : 'mailto:admin@localhost',
                'publicKey' => $publicKey,
                'privateKey' => $privateKey,
            ],
        ];

        $webPush = new WebPush($auth);
        $encodedPayload = json_encode($payload, JSON_THROW_ON_ERROR);
        $idsByEndpoint = [];

        foreach ($subscriptions as $record) {
            $idsByEndpoint[$record->endpoint] = (int) $record->id;

            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $record->endpoint,
                    'publicKey' => $record->public_key,
                    'authToken' => $record->auth_token,
                    'contentEncoding' => $record->content_encoding,
                ]),
                $encodedPayload,
            );
        }

        if ($idsByEndpoint === []) {
            return [];
        }

        $expiredIds = [];

        try {
            foreach ($webPush->flush() as $report) {
                if ($report->isSuccess()) {
                    continue;
                }

                $endpoint = $report->getEndpoint();

                if ($report->isSubscriptionExpired() && isset($idsByEndpoint[$endpoint])) {
                    $expiredIds[] = $idsByEndpoint[$endpoint];

                    continue;
                }

                Log::warning('Web Push delivery failed', [
                    'endpoint' => $endpoint,
                    'reason' => $report->getReason(),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('Web Push flush failed', ['error' => $e->getMessage()]);
        }

        return $expiredIds;
    }
}
