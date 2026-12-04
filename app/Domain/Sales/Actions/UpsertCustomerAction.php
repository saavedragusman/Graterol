<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * BR-23: registra o actualiza un cliente validando cédula (consumidor final)
 * o RIF y razón social (contribuyente).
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
     * }  $data
     */
    public function execute(array $data, ?Customer $existing = null): Customer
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

        $phone = isset($data['phone']) && trim($data['phone']) !== '' ? trim($data['phone']) : null;
        $address = isset($data['address']) && trim($data['address']) !== '' ? trim($data['address']) : null;

        return DB::transaction(function () use ($type, $documentId, $name, $phone, $address, $data, $existing): Customer {
            $duplicate = Customer::query()
                ->where('document_id', $documentId)
                ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                ->exists();

            if ($duplicate) {
                throw new InvalidArgumentException("Ya existe un cliente registrado con el documento {$documentId}.");
            }

            $customer = $existing ?? new Customer;
            $customer->fill([
                'type' => $type,
                'document_id' => $documentId,
                'name' => $name,
                'phone' => $phone,
                'address' => $address,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $customer->save();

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
