<?php

declare(strict_types=1);

namespace App\Filament\Resources\InventoryCountResource\Fields;

use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Queries\StockBalance;
use App\Support\Formatting\EsVeNumberFormatter;
use BcMath\Number;
use Filament\Forms\Components\Field;
use Illuminate\Support\Collection;

/**
 * BR-16/DEC-07 A (M4, 4.5.3): selector táctil de lotes a contar.
 *
 * Sustituye al `Select` múltiple de Filament: en tablet y móvil los chips con una X de
 * 12 px no se pueden tocar (docs/design.md §2.5 regla 2 y §2.3). Cada lote con saldo es
 * una tarjeta seleccionable entera; la rejilla es de 1 columna en móvil, 2 en tablet
 * (≥ 768 px) y 3 en escritorio (≥ 1280 px). El estado sigue siendo `batch_ids`, así que
 * `OpenInventoryCountAction` y sus pruebas no cambian.
 */
class CountableBatchPicker extends Field
{
    protected string $view = 'filament.inventory.countable-batch-picker';

    /**
     * Lotes con saldo > 0 y lo que muestra cada tarjeta: código, producto y saldo con
     * 3 decimales en formato es-VE (BR-01). El saldo sale de `StockBalance`, la única
     * fuente de saldo del código (BR-14).
     *
     * @return Collection<int, array{id: int, code: string, product: string, balance: string}>
     */
    public function getBatches(): Collection
    {
        return app(StockBalance::class)->activeBatches()
            ->map(fn (Batch $batch): array => [
                'id' => (int) $batch->getKey(),
                'code' => (string) $batch->code,
                'product' => (string) data_get($batch, 'product.name', 'Sin producto'),
                'balance' => EsVeNumberFormatter::format(
                    (string) (new Number((string) $batch->getAttribute('balance')))->round(3),
                    3,
                ),
            ])
            ->values();
    }
}
