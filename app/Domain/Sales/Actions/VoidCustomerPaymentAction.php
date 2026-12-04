<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Enums\CustomerPaymentStatus;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Settings\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * C12 / C15 / DEC-04 (A): anula un abono confirmado de cliente (permiso `sales.void`),
 * liberando sus aplicaciones sobre ventas a crédito con auditoría inmutable.
 */
class VoidCustomerPaymentAction
{
    public function execute(CustomerPayment $payment, int $userId, string $reason): CustomerPayment
    {
        $cleanReason = trim($reason);

        if ($cleanReason === '') {
            throw new InvalidArgumentException('Debe indicar el motivo de la anulación del abono.');
        }

        return DB::transaction(function () use ($payment, $userId, $cleanReason): CustomerPayment {
            // Orden canónico de bloqueos C11 (Customer -> CustomerPayment).
            Customer::query()->whereKey($payment->customer_id)->lockForUpdate()->first();

            /** @var CustomerPayment $locked */
            $locked = CustomerPayment::query()
                ->with('allocations')
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === CustomerPaymentStatus::Voided) {
                throw new RuntimeException('Este abono ya se encuentra anulado.');
            }

            $before = [
                'status' => $locked->status->value,
                'amount_usd' => (string) $locked->amount_usd,
                'currency' => $locked->currency,
                'amount' => (string) $locked->amount,
            ];

            $locked->forceFill([
                'status' => CustomerPaymentStatus::Voided,
                'voided_at' => CarbonImmutable::now('UTC'),
                'voided_by' => $userId,
                'void_reason' => $cleanReason,
            ])->save();

            AuditLog::create([
                'auditable_type' => 'customer_payment',
                'auditable_id' => $locked->id,
                'action' => 'voided',
                'user_id' => $userId,
                'reason' => mb_substr($cleanReason, 0, 255),
                'before' => $before,
                'after' => [
                    'status' => CustomerPaymentStatus::Voided->value,
                    'void_reason' => $cleanReason,
                    'voided_at' => $locked->voided_at?->toIso8601String(),
                ],
            ]);

            return $locked->fresh(['customer', 'paymentMethod', 'user', 'voidedByUser', 'allocations.sale']) ?? $locked;
        });
    }
}
