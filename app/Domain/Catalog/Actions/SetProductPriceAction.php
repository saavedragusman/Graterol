<?php

declare(strict_types=1);

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductPrice;
use App\Domain\Catalog\PriceList;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use Illuminate\Support\Facades\DB;

/**
 * BR-04 / C15: fija el precio de un producto en una lista (detal o mayor) y
 * registra auditoría inmutable con valores antes y después cuando cambia.
 */
class SetProductPriceAction
{
    public function execute(
        Product $product,
        PriceList $priceList,
        string $amount,
        ?string $currency = null,
        ?int $userId = null,
    ): ProductPrice {
        // S10: sin moneda explícita, la que se configuró en Settings.
        $currency ??= app(CompanySettings::class)->defaultCurrency();
        $normalizedAmount = bcadd($amount, '0', 4);
        $actorId = $userId ?? auth()->id();

        return DB::transaction(function () use ($product, $priceList, $normalizedAmount, $currency, $actorId): ProductPrice {
            $existing = ProductPrice::query()
                ->where('product_id', $product->id)
                ->where('price_list', $priceList->value)
                ->lockForUpdate()
                ->first();

            $before = $existing !== null ? [
                'product_id' => $product->id,
                'price_list' => $priceList->value,
                'amount' => bcadd((string) $existing->amount, '0', 4),
                'currency' => (string) $existing->currency,
            ] : null;

            if ($before !== null && $before['amount'] === $normalizedAmount && $before['currency'] === $currency) {
                return $existing;
            }

            $price = ProductPrice::updateOrCreate(
                ['product_id' => $product->id, 'price_list' => $priceList->value],
                ['amount' => $normalizedAmount, 'currency' => $currency],
            );

            AuditLog::create([
                'auditable_type' => 'product_price',
                'auditable_id' => $price->id,
                'action' => $before === null ? 'product_price.created' : 'product_price.updated',
                'user_id' => is_int($actorId) ? $actorId : null,
                'before' => $before,
                'after' => [
                    'product_id' => $product->id,
                    'price_list' => $priceList->value,
                    'amount' => $normalizedAmount,
                    'currency' => $currency,
                ],
            ]);

            return $price;
        });
    }
}
