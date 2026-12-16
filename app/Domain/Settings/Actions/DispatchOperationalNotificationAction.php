<?php

declare(strict_types=1);

namespace App\Domain\Settings\Actions;

use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use Closure;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Despacha notificaciones operativas en base de datos filtrando destinatarios activos
 * por permisos (`PermissionKey`) en una sola consulta SQL (C14, sin roles fijos).
 */
class DispatchOperationalNotificationAction
{
    /**
     * @param  list<PermissionKey>  $permissions
     * @param  OperationalAlertNotification|(Closure(User): OperationalAlertNotification)  $notification
     */
    public function execute(
        array $permissions,
        OperationalAlertNotification|Closure $notification,
        bool $dedupeOnlyUnread = true,
    ): int {
        if ($permissions === []) {
            return 0;
        }

        $permissionNames = array_map(
            static fn (PermissionKey $key): string => $key->value,
            $permissions,
        );

        // S3: sin eager load de `roles.permissions`; nadie consume la relación cargada y
        // el consumidor resuelve el permiso una sola vez por destinatario.
        $recipients = User::query()
            ->where('is_active', true)
            ->whereHas('roles.permissions', static function ($q) use ($permissionNames): void {
                $q->whereIn('name', $permissionNames);
            })
            ->get();

        if ($recipients->isEmpty()) {
            return 0;
        }

        $sent = 0;

        foreach ($recipients as $user) {
            $alert = $notification instanceof Closure ? $notification($user) : $notification;

            if ($alert->dedupeKey !== null && $this->alreadyNotified($user->id, $alert->dedupeKey, $dedupeOnlyUnread)) {
                continue;
            }

            $user->notifyNow($alert);
            $sent++;
        }

        return $sent;
    }

    /**
     * Marca como leídas todas las notificaciones no leídas que coincidan con una clave de deduplicación.
     */
    public function markReadByDedupeKey(string $dedupeKey): int
    {
        return DatabaseNotification::query()
            ->whereNull('read_at')
            ->where('data->dedupe_key', $dedupeKey)
            ->update(['read_at' => now()]);
    }

    /**
     * S1: retira del buzón el aviso cuya tarea ya no existe (recepción confirmada o borrador eliminado).
     *
     * No basta con marcarlo leído (DEC-NOTIF-03): ni la bandeja de la Oficina (Filament) ni la de la
     * PWA filtran por `read_at`, así que la fila leída seguiría viéndose y su enlace ya responde 404,
     * que es justo el clic que DEC-NOTIF-03 quería evitar. El hecho de negocio (la recepción) queda
     * registrado en `purchases`, no en el aviso.
     */
    public function resolveByDedupeKey(string $dedupeKey): int
    {
        return DatabaseNotification::query()
            ->where('data->dedupe_key', $dedupeKey)
            ->delete();
    }

    private function alreadyNotified(int $userId, string $dedupeKey, bool $onlyUnread): bool
    {
        $query = DatabaseNotification::query()
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $userId)
            ->where('data->dedupe_key', $dedupeKey);

        if ($onlyUnread) {
            $query->whereNull('read_at');
        }

        return $query->exists();
    }
}
