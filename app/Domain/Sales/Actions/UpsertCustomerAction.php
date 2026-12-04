<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use App\Domain\Settings\Models\AuditLog;
use App\Support\ValueObjects\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * BR-23 / BR-29 (DEC-06 A) / C15: registra o actualiza un cliente validando cédula/RIF,
 * autorización de crédito con plazo obligatorio y límite opcional en USD, auditando cambios de crédito.
 */
class UpsertCustomerAction
{
    // Cédula venezolana: V-12345678 / E-12345678 / P-12345678 (5 a 10 dígitos).
    private const CEDULA_PATTERN = '/^[VEP]-?\d{5,10}\z/';

    // RIF venezolano: J-12345678-9 / V-12345678-9 / E-12345678-9 / G-12345678-9 (8-9 dígitos).
    private const RIF_PATTERN = '/^[JVEGPC]-?\d{8}-?\d\z/';

    /**
     * @param  array{
     *     type: CustomerType|string,
     *     document_id: string,
     *     name: string,
     *     phone?: string|null,
     *     address?: string|null,
     *     is_active?: bool,
     *     credit_authorized?: bool,
     *     credit_limit_usd?: string|int|null,
     *     credit_term_days?: int|string|null,
     * }  $data
     */
    public function execute(array $data, ?Customer $existing = null, ?int $actorUserId = null): Customer
    {
        $type = $data['type'] instanceof CustomerType
            ? $data['type']
            : CustomerType::tryFrom($data['type']);

        if ($type === null) {
            throw new InvalidArgumentException('Tipo de cliente inválido.');
        }

        $documentId = self::normalizeDocument($type, $data['document_id']);
        $name = trim($data['name']);

        if ($name === '' || mb_strlen($name) > 180) {
            $label = $type === CustomerType::Taxpayer ? 'La razón social' : 'El nombre del cliente';
            throw new InvalidArgumentException("{$label} es obligatorio y tiene como máximo 180 caracteres.");
        }

        $phone = isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null;
        $address = isset($data['address']) && trim((string) $data['address']) !== '' ? trim((string) $data['address']) : null;

        $creditAuthorized = (bool) ($data['credit_authorized'] ?? ($existing !== null ? $existing->credit_authorized : false));
        $creditTermDays = array_key_exists('credit_term_days', $data)
            ? (int) ($data['credit_term_days'] ?? 0)
            : ($existing !== null ? (int) $existing->credit_term_days : 0);

        if ($creditAuthorized && ($creditTermDays < 1 || $creditTermDays > 3650)) {
            throw new InvalidArgumentException('Debe indicar los días de plazo del crédito (entre 1 y 3650 días).');
        }

        if (! $creditAuthorized && $creditTermDays < 0) {
            $creditTermDays = 0;
        }

        $rawLimit = array_key_exists('credit_limit_usd', $data)
            ? $data['credit_limit_usd']
            : ($existing?->credit_limit_usd);

        $creditLimitUsd = null;
        if ($rawLimit !== null && trim((string) $rawLimit) !== '') {
            $limitMoney = Money::fromString((string) $rawLimit);
            if ($limitMoney->compareTo(Money::zero()) <= 0) {
                throw new InvalidArgumentException('Si fija un límite de crédito en USD, debe ser mayor a cero.');
            }
            $creditLimitUsd = $limitMoney->toInternalString();
        }

        return DB::transaction(function () use (
            $type,
            $documentId,
            $name,
            $phone,
            $address,
            $data,
            $existing,
            $creditAuthorized,
            $creditLimitUsd,
            $creditTermDays,
            $actorUserId,
        ): Customer {
            $duplicate = Customer::query()
                ->where('document_id', $documentId)
                ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                ->exists();

            if ($duplicate) {
                throw new InvalidArgumentException("Ya existe un cliente registrado con el documento {$documentId}.");
            }

            $beforeCredit = $existing !== null ? [
                'credit_authorized' => (bool) $existing->credit_authorized,
                'credit_limit_usd' => $existing->credit_limit_usd !== null ? (string) $existing->credit_limit_usd : null,
                'credit_term_days' => (int) $existing->credit_term_days,
            ] : null;

            $customer = $existing ?? new Customer;
            $customer->fill([
                'type' => $type,
                'document_id' => $documentId,
                'name' => $name,
                'phone' => $phone,
                'address' => $address,
                'is_active' => (bool) ($data['is_active'] ?? ($existing !== null ? $existing->is_active : true)),
                'credit_authorized' => $creditAuthorized,
                'credit_limit_usd' => $creditLimitUsd,
                'credit_term_days' => $creditTermDays,
            ]);
            $customer->save();

            $afterCredit = [
                'credit_authorized' => $customer->credit_authorized,
                'credit_limit_usd' => $customer->credit_limit_usd !== null ? (string) $customer->credit_limit_usd : null,
                'credit_term_days' => (int) $customer->credit_term_days,
            ];

            if ($beforeCredit !== null && $beforeCredit !== $afterCredit) {
                AuditLog::create([
                    'auditable_type' => 'customer',
                    'auditable_id' => $customer->id,
                    'action' => 'credit_updated',
                    'user_id' => $actorUserId,
                    'before' => $beforeCredit,
                    'after' => $afterCredit,
                ]);
            }

            return $customer;
        });
    }

    /**
     * Normaliza cédula (V-12345678) o RIF (J-12345678-9) y valida el formato según BR-23.
     */
    public static function normalizeDocument(CustomerType $type, string $raw): string
    {
        $clean = strtoupper(preg_replace('/\s+/', '', trim($raw)) ?? '');

        if ($type === CustomerType::FinalConsumer) {
            if (preg_match('/^\d{5,10}\z/', $clean) === 1) {
                $clean = 'V-'.$clean;
            }

            if (preg_match(self::CEDULA_PATTERN, $clean) !== 1) {
                throw new InvalidArgumentException('La cédula del consumidor final debe tener el formato V-12345678 o E-12345678.');
            }

            $letter = $clean[0];
            $digits = ltrim(substr($clean, 1), '-');

            return "{$letter}-{$digits}";
        }

        if (preg_match(self::RIF_PATTERN, $clean) !== 1) {
            throw new InvalidArgumentException('El RIF del contribuyente debe tener el formato J-12345678-9 (o V/E/G/P/C).');
        }

        $letter = $clean[0];
        $digits = str_replace('-', '', substr($clean, 1));
        $body = substr($digits, 0, 8);
        $check = substr($digits, 8, 1);

        return "{$letter}-{$body}-{$check}";
    }
}
