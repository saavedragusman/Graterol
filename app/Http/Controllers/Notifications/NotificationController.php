<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Domain\Purchasing\Actions\PruneResolvedPendingReceiptAlertsAction;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Buzón JSON de notificaciones operativas para la PWA.
 * Cada operación acota estrictamente al usuario autenticado (C14).
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        $this->reconcileResolvedAlerts();

        $items = $user->notifications()
            ->latest()
            ->limit(20)
            ->get()
            ->map(static function (DatabaseNotification $notification): array {
                /** @var array<string, mixed> $data */
                $data = $notification->data;
                $actions = is_array($data['actions'] ?? null) ? $data['actions'] : [];
                $firstAction = is_array($actions[0] ?? null) ? $actions[0] : [];

                return [
                    'id' => $notification->id,
                    'title' => (string) ($data['title'] ?? 'Notificación'),
                    'body' => (string) ($data['body'] ?? ''),
                    'tone' => (string) ($data['tone'] ?? $data['status'] ?? 'info'),
                    'category' => (string) ($data['category'] ?? 'general'),
                    'url' => (string) ($data['url'] ?? $firstAction['url'] ?? '/admin'),
                    'read_at' => $notification->read_at?->toIso8601String(),
                    'created_at' => $notification->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'items' => $items,
        ]);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        /** @var DatabaseNotification $item */
        $item = $user->notifications()->findOrFail($notification);
        $item->markAsRead();

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
        ]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'unread_count' => 0,
        ]);
    }

    /**
     * S1: el buzón se lee cada 30 s desde la PWA, así que aquí se reconcilia el aviso de
     * recepción pendiente con el estado real de la compra. Es best-effort: un fallo de
     * limpieza nunca puede impedir que el usuario vea su buzón (C5).
     */
    private function reconcileResolvedAlerts(): void
    {
        try {
            app(PruneResolvedPendingReceiptAlertsAction::class)->execute();
        } catch (Throwable $e) {
            Log::warning("No se pudo reconciliar el buzón de notificaciones: {$e->getMessage()}");
        }
    }

    private function authenticatedUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
