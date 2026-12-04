<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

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
}
