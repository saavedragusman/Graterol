<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Settings\Models\PaymentMethod;
use Illuminate\Database\Seeder;

/**
 * BR-19 / BR-20 / BR-21 (DEC-03): métodos de pago iniciales estándar para Venezuela.
 * Idempotente: no sobrescribe métodos ya editados en pantalla.
 */
class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        $methods = [
            [
                'code' => 'cash_ves',
                'name' => 'Efectivo Bs',
                'currency' => 'VES',
                'is_cash' => true,
                'requires_reference' => false,
                'applies_igtf' => false,
                'icon' => 'banknotes',
                'sort_order' => 10,
                'is_active' => true,
            ],
            [
                'code' => 'pago_movil',
                'name' => 'Pago Móvil',
                'currency' => 'VES',
                'is_cash' => false,
                'requires_reference' => true,
                'applies_igtf' => false,
                'icon' => 'smartphone',
                'sort_order' => 20,
                'is_active' => true,
            ],
            [
                'code' => 'pos_card',
                'name' => 'Punto de venta',
                'currency' => 'VES',
                'is_cash' => false,
                'requires_reference' => true,
                'applies_igtf' => false,
                'icon' => 'credit-card',
                'sort_order' => 30,
                'is_active' => true,
            ],
            [
                'code' => 'transfer_ves',
                'name' => 'Transferencia Bs',
                'currency' => 'VES',
                'is_cash' => false,
                'requires_reference' => true,
                'applies_igtf' => false,
                'icon' => 'building-library',
                'sort_order' => 40,
                'is_active' => true,
            ],
            [
                'code' => 'cash_usd',
                'name' => 'Efectivo USD',
                'currency' => 'USD',
                'is_cash' => true,
                'requires_reference' => false,
                'applies_igtf' => true,
                'icon' => 'currency-dollar',
                'sort_order' => 50,
                'is_active' => true,
            ],
            [
                'code' => 'zelle',
                'name' => 'Zelle',
                'currency' => 'USD',
                'is_cash' => false,
                'requires_reference' => true,
                'applies_igtf' => true,
                'icon' => 'bolt',
                'sort_order' => 60,
                'is_active' => true,
            ],
        ];

        foreach ($methods as $method) {
            PaymentMethod::firstOrCreate(['code' => $method['code']], $method);
        }
    }
}
