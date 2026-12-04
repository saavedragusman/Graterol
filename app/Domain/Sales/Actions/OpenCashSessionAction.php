<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\CashSessionCount;
use App\Domain\Settings\Models\PaymentMethod;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-21 (DEC-08 A): abre una sesión de caja para un cajero (solo una abierta por usuario).
 */
class OpenCashSessionAction
{
    /**
     * @param  array<int, string>  $openingAmounts  mapa payment_method_id => monto inicial (2 dec, ≥ 0)
     */
    public function execute(int $userId, array $openingAmounts = [], ?string $notes = null): CashSession
    {
        return DB::transaction(function () use ($userId, $openingAmounts, $notes): CashSession {
            $alreadyOpen = CashSession::query()
                ->where('user_id', $userId)
                ->where('status', CashSessionStatus::Open->value)
                ->lockForUpdate()
                ->exists();

            if ($alreadyOpen) {
                throw new RuntimeException('Ya tienes una sesión de caja abierta. Ciérrala antes de abrir una nueva.');
            }

            $session = CashSession::create([
                'user_id' => $userId,
                'status' => CashSessionStatus::Open,
                'opened_at' => CarbonImmutable::now('UTC'),
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]);

            $methods = PaymentMethod::active()->get();

            foreach ($methods as $method) {
                $rawAmount = $openingAmounts[$method->id] ?? '0.00';
                $opening = Money::fromString($rawAmount);

                if ($opening->isNegative()) {
                    throw new InvalidArgumentException("El fondo inicial de {$method->name} no puede ser negativo.");
                }

                CashSessionCount::create([
                    'cash_session_id' => $session->id,
                    'payment_method_id' => $method->id,
                    'currency' => $method->currency,
                    'opening_amount' => $opening->toInternalString(),
                    'expected_amount' => $opening->toInternalString(),
                ]);
            }

            return $session->load('counts.paymentMethod');
        });
    }
}
