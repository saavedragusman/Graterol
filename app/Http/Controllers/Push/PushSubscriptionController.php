<?php

declare(strict_types=1);

namespace App\Http\Controllers\Push;

use App\Domain\Settings\Actions\DeletePushSubscriptionAction;
use App\Domain\Settings\Actions\SavePushSubscriptionAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Push\DeletePushSubscriptionRequest;
use App\Http\Requests\Push\StorePushSubscriptionRequest;
use Illuminate\Http\JsonResponse;

class PushSubscriptionController extends Controller
{
    public function store(StorePushSubscriptionRequest $request, SavePushSubscriptionAction $action): JsonResponse
    {
        /** @var array{p256dh: string, auth: string} $keys */
        $keys = $request->validated('keys');
        $encoding = $request->validated('contentEncoding');

        $action->execute(
            userId: (int) $request->user()->id,
            endpoint: (string) $request->validated('endpoint'),
            publicKey: $keys['p256dh'],
            authToken: $keys['auth'],
            contentEncoding: is_string($encoding) && $encoding !== '' ? $encoding : 'aes128gcm',
            userAgent: $request->userAgent(),
        );

        return response()->json(['ok' => true]);
    }

    public function destroy(DeletePushSubscriptionRequest $request, DeletePushSubscriptionAction $action): JsonResponse
    {
        $action->execute(
            userId: (int) $request->user()->id,
            endpoint: (string) $request->validated('endpoint'),
        );

        return response()->json(['ok' => true]);
    }
}
