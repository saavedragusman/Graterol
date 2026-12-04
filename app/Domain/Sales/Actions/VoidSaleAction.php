<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Fiscal\Contracts\FiscalGateway;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Inventory\Actions\RestoreStockFromSaleAction;
use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-03 / C10 / C12 / C15 / DEC-09 (A): anula una venta confirmada (permiso sales.void),
 * reingresa el stock exacto al kardex, anula su documento fiscal si existe y audita la operación.
 */
class VoidSaleAction
{
    public function __construct(
        private readonly RestoreStockFromSaleAction $restoreStock,
        private readonly FiscalGateway $fiscalGateway,
    ) {}

    public function execute(Sale $sale, int $userId, string $reason): Sale
    {
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw new InvalidArgumentException('Debe indicar el motivo de la anulación.');
        }

        return DB::transaction(function () use ($sale, $userId, $cleanReason): Sale {
            // Orden canónico de bloqueos C11 (Customer -> Sale) evita carreras y deadlocks con abonos concurrentes.
            if ($sale->customer_id !== null) {
                Customer::query()->whereKey($sale->customer_id)->lockForUpdate()->first();
            }

            /** @var Sale $locked */
            $locked = Sale::query()
                ->with(['fiscalDocument', 'returns'])
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === SaleStatus::Voided) {
                throw new RuntimeException('Esta venta ya se encuentra anulada.');
            }

            if ($locked->returns->isNotEmpty()) {
                throw new RuntimeException('No se puede anular una venta que ya tiene devoluciones registradas.');
            }

            $hasActivePayments = $locked->paymentAllocations()
                ->whereHas('payment', fn ($query) => $query->where('status', CustomerPaymentStatus::Confirmed->value))
                ->exists();

            if ($hasActivePayments) {
                throw new RuntimeException('No se puede anular una venta a crédito que tiene abonos activos aplicados; anule primero los abonos.');
            }

            $before = [
                'status' => $locked->status->value,
                'total_ves' => (string) $locked->total_ves,
                'total_usd' => (string) $locked->total_usd,
            ];

            $locked->forceFill([
                'status' => SaleStatus::Voided,
                'voided_at' => CarbonImmutable::now('UTC'),
                'voided_by' => $userId,
                'void_reason' => $cleanReason,
            ])->save();

            $this->restoreStock->restoreAllForSale($locked->id, $userId, "Anulación de venta {$locked->code}: {$cleanReason}");

            $fiscalDoc = $locked->fiscalDocument;
            if ($fiscalDoc !== null && $fiscalDoc->status === FiscalDocumentStatus::Registered) {
                $this->fiscalGateway->void($fiscalDoc, $userId, $cleanReason);
            }

            AuditLog::create([
                'auditable_type' => 'sale',
                'auditable_id' => $locked->id,
                'action' => 'voided',
                'user_id' => $userId,
                'before' => $before,
                'after' => [
                    'status' => SaleStatus::Voided->value,
                    'void_reason' => $cleanReason,
                    'voided_at' => $locked->voided_at?->toIso8601String(),
                ],
            ]);

            return $locked->fresh(['lines', 'payments.paymentMethod', 'fiscalDocument', 'customer']) ?? $locked;
        });
    }
}
