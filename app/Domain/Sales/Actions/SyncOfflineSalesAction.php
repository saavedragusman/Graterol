<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\PermissionKey;
use App\Notifications\OperationalAlertNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BR-26: sincroniza un lote de ventas generadas sin conexión en orden cronológico.
 * Cada venta se procesa en su propia transacción e idempotencia por `client_uuid`.
 */
class SyncOfflineSalesAction
{
    public function __construct(
        private readonly CreateSaleAction $createSale,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $offlineSales
     * @return list<array{
     *     client_uuid: string,
     *     status: 'synced'|'duplicate'|'error',
     *     sale_id?: int,
     *     sale_code?: string,
     *     has_sync_discrepancy?: bool,
     *     needs_inventory_adjustment?: bool,
     *     is_duplicate_invoice?: bool,
     *     total_ves?: string,
     *     total_usd?: string,
     *     error?: string,
     * }>
     */
    public function execute(array $offlineSales, int $userId): array
    {
        usort($offlineSales, static function (array $a, array $b): int {
            return strcmp((string) ($a['sold_at'] ?? ''), (string) ($b['sold_at'] ?? ''));
        });

        $results = [];

        foreach ($offlineSales as $payload) {
            $clientUuid = (string) ($payload['client_uuid'] ?? '');

            try {
                $payload['created_offline'] = true;
                /** @var array{
                 *     client_uuid?: string|null,
                 *     cash_session_id?: int|null,
                 *     customer_id?: int|null,
                 *     customer?: array{type: string, document_id: string, name: string, phone?: ?string, address?: ?string}|null,
                 *     price_list?: string|null,
                 *     lines: list<array{product_id: int, quantity: string, scale_barcode?: ?string}>,
                 *     payments: list<array{payment_method_id: int, amount: string, reference?: ?string}>,
                 *     change_currency?: string|null,
                 *     change_payment_method_id?: int|null,
                 *     invoice_number?: string|null,
                 *     control_number?: string|null,
                 *     created_offline?: bool,
                 *     sold_at?: string|null,
                 *     provisional?: array{exchange_rate?: ?string, total_ves?: ?string, total_usd?: ?string, line_prices?: array<int, string>}|null,
                 * } $typedPayload
                 */
                $typedPayload = $payload;
                $result = $this->createSale->execute($typedPayload, $userId);

                $results[] = [
                    'client_uuid' => $result->sale->client_uuid,
                    'status' => $result->wasDuplicate ? 'duplicate' : 'synced',
                    'sale_id' => $result->sale->id,
                    'sale_code' => $result->sale->code,
                    'has_sync_discrepancy' => $result->sale->has_sync_discrepancy,
                    'needs_inventory_adjustment' => $result->sale->needs_inventory_adjustment,
                    'is_duplicate_invoice' => $result->fiscalDocument !== null && $result->fiscalDocument->is_duplicate_number,
                    'total_ves' => (string) $result->sale->total_ves,
                    'total_usd' => (string) $result->sale->total_usd,
                ];

                // DEC-NOTIF-02: la notificación es best-effort; va después de registrar el
                // resultado para que un fallo al notificar no convierta una venta confirmada en error.
                if (
                    ! $result->wasDuplicate
                    && ($result->sale->has_sync_discrepancy || $result->sale->needs_inventory_adjustment)
                ) {
                    $this->notifyDiscrepancy($result->sale);
                }
            } catch (Throwable $e) {
                $results[] = [
                    'client_uuid' => $clientUuid,
                    'status' => 'error',
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $results;
    }

    /**
     * Despacha la alerta de discrepancia sin poder afectar el resultado de la
     * sincronización: se ejecuta tras el commit y cualquier fallo solo se registra.
     */
    private function notifyDiscrepancy(Sale $sale): void
    {
        DB::afterCommit(static function () use ($sale): void {
            try {
                $detail = match (true) {
                    $sale->has_sync_discrepancy && $sale->needs_inventory_adjustment => 'Diferencia de precio/tasa y ajuste de inventario pendiente.',
                    $sale->has_sync_discrepancy => 'Diferencia entre total provisional offline y recálculo del servidor.',
                    default => 'Vendida sin stock disponible; requiere ajuste de inventario.',
                };

                app(DispatchOperationalNotificationAction::class)->execute(
                    [PermissionKey::SalesView],
                    new OperationalAlertNotification(
                        title: "Discrepancia al sincronizar {$sale->code}",
                        body: $detail,
                        url: "/admin/sales/{$sale->id}",
                        tone: 'warning',
                        category: 'sync_discrepancy',
                        dedupeKey: "sale-discrepancy:{$sale->id}",
                        actionLabel: 'Revisar venta',
                    ),
                );
            } catch (Throwable $e) {
                Log::warning("No se pudo notificar la discrepancia de sincronización de la venta {$sale->code}: {$e->getMessage()}");
            }
        });
    }
}
