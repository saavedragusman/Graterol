<?php

declare(strict_types=1);

namespace App\Domain\Settings\Actions;

use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\PaymentMethod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * C3 / C6 / C15: crea o actualiza un método de pago configurable y registra auditoría.
 */
class SavePaymentMethodAction
{
    /**
     * @param  array{
     *     name: string,
     *     code?: string|null,
     *     currency: string,
     *     is_cash?: bool,
     *     requires_reference?: bool,
     *     applies_igtf?: bool,
     *     icon?: string|null,
     *     sort_order?: int,
     *     is_active?: bool,
     * }  $data
     */
    public function execute(array $data, ?PaymentMethod $existing = null, ?int $userId = null): PaymentMethod
    {
        $name = trim($data['name']);

        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('El nombre del método de pago es obligatorio y tiene como máximo 100 caracteres.');
        }

        $currency = strtoupper(trim($data['currency']));

        if (! in_array($currency, CompanySettings::CURRENCIES, true)) {
            throw new InvalidArgumentException('La moneda del método de pago debe ser VES o USD.');
        }

        $code = trim((string) ($data['code'] ?? ''));

        if ($code === '') {
            $code = $existing !== null ? $existing->code : Str::slug($name, '_');
        }

        $code = strtolower($code);

        if (preg_match('/^[a-z0-9_-]{2,40}\z/', $code) !== 1) {
            throw new InvalidArgumentException('El código debe tener entre 2 y 40 caracteres alfanuméricos, guiones o guiones bajos.');
        }

        $payload = [
            'code' => $code,
            'name' => $name,
            'currency' => $currency,
            'is_cash' => (bool) ($data['is_cash'] ?? false),
            'requires_reference' => (bool) ($data['requires_reference'] ?? false),
            'applies_igtf' => (bool) ($data['applies_igtf'] ?? false),
            'icon' => isset($data['icon']) && trim($data['icon']) !== '' ? trim($data['icon']) : null,
            'sort_order' => max(0, (int) ($data['sort_order'] ?? 0)),
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];

        return DB::transaction(function () use ($payload, $existing, $userId): PaymentMethod {
            $duplicate = PaymentMethod::query()
                ->where('code', $payload['code'])
                ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                ->exists();

            if ($duplicate) {
                throw new InvalidArgumentException("Ya existe un método de pago con el código {$payload['code']}.");
            }

            $before = $existing?->only(array_keys($payload));

            $method = $existing ?? new PaymentMethod;
            $method->fill($payload);
            $method->save();

            AuditLog::create([
                'auditable_type' => 'payment_method',
                'auditable_id' => $method->id,
                'action' => $existing === null ? 'created' : 'updated',
                'user_id' => $userId,
                'before' => $before,
                'after' => $method->only(array_keys($payload)),
            ]);

            return $method;
        });
    }
}
