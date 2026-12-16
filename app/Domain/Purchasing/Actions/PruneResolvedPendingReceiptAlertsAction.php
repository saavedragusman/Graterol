<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Actions;

use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use Illuminate\Notifications\DatabaseNotification;

/**
 * S1/BR-06: reconcilia el buzón con el estado real de las compras.
 *
 * Un aviso `pending-receipt:{id}` solo tiene sentido mientras la compra siga en borrador.
 * Las filas resueltas antes de esta corrección (o las que dejó una marca de lectura que
 * ninguna bandeja respeta) se retiran aquí, de modo que el buzón de la Oficina y la hoja
 * de la PWA convergen sin depender de que alguien vuelva a recibir o borrar esa compra.
 */
class PruneResolvedPendingReceiptAlertsAction
{
    private const string DEDUPE_PREFIX = 'pending-receipt:';

    public function execute(): int
    {
        // La identidad del aviso es su clave de deduplicación (DEC-NOTIF-03), no la categoría:
        // así la reconciliación sobrevive a cualquier cambio de etiqueta del aviso.
        $alerts = DatabaseNotification::query()
            ->where('data->dedupe_key', 'like', self::DEDUPE_PREFIX.'%')
            ->get(['id', 'data']);

        if ($alerts->isEmpty()) {
            return 0;
        }

        /** @var list<int> $purchaseIds */
        $purchaseIds = $alerts
            ->map(static fn (DatabaseNotification $notification): int => (int) substr(
                (string) ($notification->data['dedupe_key'] ?? ''),
                strlen(self::DEDUPE_PREFIX),
            ))
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        /** @var list<int> $stillPending */
        $stillPending = Purchase::query()
            ->whereIn('id', $purchaseIds)
            ->where('status', 'draft')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $staleKeys = $alerts
            ->reject(static fn (DatabaseNotification $notification): bool => in_array(
                (int) substr((string) ($notification->data['dedupe_key'] ?? ''), strlen(self::DEDUPE_PREFIX)),
                $stillPending,
                true,
            ))
            ->map(static fn (DatabaseNotification $notification): string => (string) ($notification->data['dedupe_key'] ?? ''))
            ->filter(static fn (string $key): bool => $key !== '')
            ->unique()
            ->values();

        $removed = 0;
        $dispatcher = app(DispatchOperationalNotificationAction::class);

        foreach ($staleKeys as $key) {
            $removed += $dispatcher->resolveByDedupeKey($key);
        }

        return $removed;
    }
}
