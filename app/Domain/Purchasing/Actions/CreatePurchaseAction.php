<?php

declare(strict_types=1);

namespace App\Domain\Purchasing\Actions;

use App\Domain\Purchasing\Actions\Concerns\ValidatesPurchasableProducts;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\PermissionKey;
use App\Jobs\SendPendingReceiptPushJob;
use App\Notifications\OperationalAlertNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * BR-02/BR-07/DEC-01: crea la compra en borrador (oficina), con la tasa BCV
 * vigente guardada (C13). Solo se puede comprar materia prima o reventa
 * (DEC-05); los derivados salen únicamente del despiece propio (M3).
 */
class CreatePurchaseAction
{
    use ValidatesPurchasableProducts;

    /**
     * @param  array<int, array{product_id: int, invoiced_weight_kg: string, line_amount: string, invoiced_pieces?: int|null}>  $lines
     */
    public function execute(
        int $supplierId,
        string $invoiceNumber,
        CarbonInterface $invoiceDate,
        array $lines,
        string $freightAmount = '0.00',
        string $otherCostsAmount = '0.00',
        ?string $otherCostsNote = null,
        ?string $currency = null,
        ?int $createdBy = null,
    ): Purchase {
        // S10: sin moneda explícita, la que se configuró en Settings.
        $currency ??= app(CompanySettings::class)->defaultCurrency();

        $rate = ExchangeRate::current();

        if ($rate === null) {
            throw new RuntimeException('No hay una tasa BCV registrada; registre una antes de crear la compra.');
        }

        $this->assertPurchasableProducts($lines);

        return DB::transaction(function () use ($supplierId, $invoiceNumber, $invoiceDate, $lines, $freightAmount, $otherCostsAmount, $otherCostsNote, $currency, $createdBy, $rate) {
            $duplicate = Purchase::where('supplier_id', $supplierId)
                ->where('supplier_invoice_number', $invoiceNumber)
                ->exists();

            if ($duplicate) {
                throw new RuntimeException('Ya existe una compra con ese número de factura para este proveedor.');
            }

            $purchase = Purchase::create([
                'supplier_id' => $supplierId,
                'supplier_invoice_number' => $invoiceNumber,
                'supplier_invoice_date' => $invoiceDate,
                'currency' => $currency,
                'exchange_rate' => $rate->rate,
                'freight_amount' => $freightAmount,
                'other_costs_amount' => $otherCostsAmount,
                'other_costs_note' => $otherCostsNote,
                'status' => 'draft',
                'created_by' => $createdBy,
            ]);

            foreach ($lines as $line) {
                $purchase->lines()->create([
                    'product_id' => $line['product_id'],
                    'invoiced_weight_kg' => $line['invoiced_weight_kg'],
                    'invoiced_pieces' => $line['invoiced_pieces'] ?? null,
                    'line_amount' => $line['line_amount'],
                ]);
            }

            SendPendingReceiptPushJob::dispatch($purchase->id)->afterCommit();

            $purchaseId = $purchase->id;
            $invoiceNumber = $purchase->supplier_invoice_number;
            $linesCount = count($lines);
            DB::afterCommit(static function () use ($purchaseId, $invoiceNumber, $linesCount): void {
                // DEC-NOTIF-03: la notificación es best-effort y no puede tumbar la compra ya creada.
                try {
                    // `purchases.supplier_id` es NOT NULL con FK, así que `?->supplier` nunca es
                    // null cuando la compra existe; Larastan (nivel 6) rechaza el nullsafe extra.
                    $supplierName = Purchase::with('supplier')->find($purchaseId)?->supplier->name ?? 'Proveedor';
                    $linesLabel = $linesCount === 1 ? '1 línea' : "{$linesCount} líneas";

                    app(DispatchOperationalNotificationAction::class)->execute(
                        [PermissionKey::PurchasingReceive],
                        new OperationalAlertNotification(
                            title: 'Nueva recepción pendiente',
                            body: "{$supplierName} · Factura {$invoiceNumber} ({$linesLabel})",
                            url: "/purchasing/receipts/{$purchaseId}",
                            tone: 'info',
                            category: 'pending_receipt',
                            dedupeKey: "pending-receipt:{$purchaseId}",
                            actionLabel: 'Ir a recibir',
                        ),
                    );
                } catch (Throwable $e) {
                    Log::warning("No se pudo notificar la nueva recepción pendiente de la compra {$purchaseId}: {$e->getMessage()}");
                }
            });

            return $purchase->load('lines');
        });
    }
}
