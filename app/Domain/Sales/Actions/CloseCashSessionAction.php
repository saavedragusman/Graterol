<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\CashSessionCount;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Domain\Settings\Models\AuditLog;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-21 / BR-26 / C12 / C15: cierra una sesión de caja comparando esperado vs contado por método,
 * registrando la diferencia y escribiendo auditoría inmutable.
 */
class CloseCashSessionAction
{
    public function __construct(
        private readonly CashSessionExpectedCalculator $calculator = new CashSessionExpectedCalculator,
    ) {}

    /**
     * @param  array<int, string>  $countedAmounts  mapa payment_method_id => monto contado (2 dec, ≥ 0)
     */
    public function execute(
        CashSession $cashSession,
        int $closedByUserId,
        array $countedAmounts,
        ?string $notes = null,
        bool $hasPendingOfflineSales = false,
    ): CashSession {
        if ($hasPendingOfflineSales) {
            throw new RuntimeException('No se puede cerrar la caja mientras haya ventas pendientes de sincronizar.');
        }

        return DB::transaction(function () use ($cashSession, $closedByUserId, $countedAmounts, $notes): CashSession {
            /** @var CashSession $locked */
            $locked = CashSession::query()
                ->whereKey($cashSession->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isOpen()) {
                throw new RuntimeException('Esta sesión de caja ya está cerrada y no puede modificarse.');
            }

            $expectedRows = $this->calculator->calculate($locked);
            $auditCounts = [];

            foreach ($expectedRows as $row) {
                $methodId = $row['payment_method_id'];
                $expected = Money::fromString($row['expected_amount']);

                $rawCounted = $countedAmounts[$methodId] ?? '0.00';
                $counted = Money::fromString($rawCounted);

                if ($counted->isNegative()) {
                    throw new InvalidArgumentException("El monto contado para {$row['name']} no puede ser negativo.");
                }

                $difference = $counted->sub($expected);

                CashSessionCount::updateOrCreate(
                    [
                        'cash_session_id' => $locked->id,
                        'payment_method_id' => $methodId,
                    ],
                    [
                        'currency' => $row['currency'],
                        'opening_amount' => $row['opening_amount'],
                        'expected_amount' => $expected->toInternalString(),
                        'counted_amount' => $counted->toInternalString(),
                        'difference_amount' => $difference->toInternalString(),
                    ],
                );

                $auditCounts[] = [
                    'payment_method' => $row['name'],
                    'currency' => $row['currency'],
                    'opening' => $row['opening_amount'],
                    'expected' => $expected->toInternalString(),
                    'counted' => $counted->toInternalString(),
                    'difference' => $difference->toInternalString(),
                ];
            }

            $before = [
                'status' => $locked->status->value,
                'closed_at' => null,
            ];

            $locked->forceFill([
                'status' => CashSessionStatus::Closed,
                'closed_at' => CarbonImmutable::now('UTC'),
                'closed_by' => $closedByUserId,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : $locked->notes,
            ])->save();

            // C15: auditoría obligatoria del cierre de caja.
            AuditLog::create([
                'auditable_type' => 'cash_session',
                'auditable_id' => $locked->id,
                'action' => 'closed',
                'user_id' => $closedByUserId,
                'before' => $before,
                'after' => [
                    'status' => CashSessionStatus::Closed->value,
                    'closed_at' => $locked->closed_at?->toIso8601String(),
                    'counts' => $auditCounts,
                ],
            ]);

            return $locked->load('counts.paymentMethod');
        });
    }
}
