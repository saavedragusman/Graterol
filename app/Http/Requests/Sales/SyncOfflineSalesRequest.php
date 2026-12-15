<?php

declare(strict_types=1);

namespace App\Http\Requests\Sales;

use App\Domain\Sales\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;

class SyncOfflineSalesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Sale::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'sales' => ['required', 'array', 'min:1', 'max:100'],
            'sales.*.client_uuid' => ['required', 'uuid'],
            'sales.*.cash_session_id' => ['nullable', 'integer'],
            'sales.*.customer_id' => ['required_without:sales.*.customer', 'nullable', 'integer'],
            'sales.*.customer' => ['required_without:sales.*.customer_id', 'nullable', 'array'],
            'sales.*.customer.type' => ['required_with:sales.*.customer', 'string', 'in:final_consumer,taxpayer'],
            'sales.*.customer.document_id' => ['required_with:sales.*.customer', 'string', 'max:30'],
            'sales.*.customer.name' => ['required_with:sales.*.customer', 'string', 'max:180'],
            'sales.*.customer.phone' => ['nullable', 'string', 'max:40'],
            'sales.*.customer.address' => ['nullable', 'string', 'max:255'],
            'sales.*.price_list' => ['nullable', 'string', 'in:detail,wholesale'],
            'sales.*.lines' => ['required', 'array', 'min:1'],
            'sales.*.lines.*.product_id' => ['required', 'integer'],
            'sales.*.lines.*.quantity' => ['required', 'regex:/^\d+(?:\.\d{1,3})?\z/'],
            'sales.*.lines.*.scale_barcode' => ['nullable', 'string', 'max:32'],
            'sales.*.payments' => ['required', 'array', 'min:1'],
            'sales.*.payments.*.payment_method_id' => ['required', 'integer'],
            'sales.*.payments.*.amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?\z/'],
            'sales.*.payments.*.reference' => ['nullable', 'string', 'max:60'],
            'sales.*.change_currency' => ['nullable', 'string', 'in:VES,USD'],
            'sales.*.change_payment_method_id' => ['nullable', 'integer'],
            'sales.*.invoice_number' => ['nullable', 'string', 'max:40'],
            'sales.*.control_number' => ['nullable', 'string', 'max:40'],
            'sales.*.sold_at' => ['nullable', 'date'],
            'sales.*.provisional' => ['nullable', 'array'],
        ];
    }
}
