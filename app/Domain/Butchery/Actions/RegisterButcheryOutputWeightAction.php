<?php

declare(strict_types=1);

namespace App\Domain\Butchery\Actions;

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryOrderLine;
use App\Support\Formatting\EsVeNumberFormatter;
use BcMath\Number;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-09/BR-10: el carnicero pesa cada corte (puede ser 0). Valida desde el
 * registro que la suma de salidas no supere los kg de entrada; el costeo y
 * creación de lotes ocurren al cerrar la orden.
 */
class RegisterButcheryOutputWeightAction
{
    public function execute(int $orderLineId, string $actualWeightKg): ButcheryOrderLine
    {
        if ((new Number($actualWeightKg))->compare(new Number('0')) < 0) {
            throw new InvalidArgumentException('El peso real no puede ser negativo.');
        }

        return DB::transaction(function () use ($orderLineId, $actualWeightKg) {
            $line = ButcheryOrderLine::findOrFail($orderLineId);
            $order = ButcheryOrder::whereKey($line->order_id)->lockForUpdate()->first();

            if ($order === null || $order->status !== 'open') {
                throw new RuntimeException('Solo se puede registrar peso en una orden abierta.');
            }

            $otherWeights = ButcheryOrderLine::where('order_id', $order->id)
                ->where('id', '!=', $line->id)
                ->whereNotNull('actual_weight_kg')
                ->pluck('actual_weight_kg');

            $otherTotal = new Number('0');
            foreach ($otherWeights as $weight) {
                $otherTotal = $otherTotal->add(new Number((string) $weight));
            }

            $inputWeight = new Number((string) $order->input_weight_kg);
            $projectedTotal = $otherTotal->add(new Number($actualWeightKg));

            if ($projectedTotal->compare($inputWeight) > 0) {
                $remaining = $inputWeight->sub($otherTotal);
                if ($remaining->compare(new Number('0')) < 0) {
                    $remaining = new Number('0');
                }

                throw new RuntimeException(
                    'Las salidas ('.EsVeNumberFormatter::formatKg((string) $projectedTotal)
                    .' kg) superan los kg de entrada ('.EsVeNumberFormatter::formatKg((string) $inputWeight)
                    .' kg). Máximo disponible para este corte: '.EsVeNumberFormatter::formatKg((string) $remaining).' kg.'
                );
            }

            $weight = new Number($actualWeightKg);
            $deviation = $weight->div($inputWeight, 10)
                ->mul(new Number('100'))
                ->sub(new Number((string) $line->expected_yield_percent))
                ->round(2);

            $line->update([
                'actual_weight_kg' => $actualWeightKg,
                'deviation_percent' => (string) $deviation,
            ]);

            return $line;
        });
    }
}
