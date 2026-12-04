<?php

declare(strict_types=1);

namespace App\Http\Requests\Sales;

use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;

class StoreSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null || ! $user->can('create', Sale::class)) {
            return false;
        }

        if ($this->input('payment_condition') === PaymentCondition::Credit->value && ! $user->can('sellOnCredit', Sale::class)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isCredit = $this->input('payment_condition') === PaymentCondition::Credit->value;

        return [
            'client_uuid' => ['nullable', 'uuid'],
            'cash_session_id' => ['nullable', 'integer', 'exists:cash_sessions,id'],
            'customer_id' => ['required_without:customer', 'nullable', 'integer', 'exists:customers,id'],
            'customer' => ['required_without:customer_id', 'nullable', 'array'],
            'customer.type' => ['required_with:customer', 'string', 'in:final_consumer,taxpayer'],
            'customer.document_id' => ['required_with:customer', 'string', 'max:30'],
            'customer.name' => ['required_with:customer', 'string', 'max:180'],
            'customer.phone' => ['nullable', 'string', 'max:40'],
            'customer.address' => ['nullable', 'string', 'max:255'],
            'price_list' => ['nullable', 'string', 'in:detail,wholesale'],
            'payment_condition' => ['nullable', 'string', 'in:cash,credit'],
            'credit_override' => ['nullable', 'array'],
            'credit_override.approved' => ['nullable', 'boolean'],
            'credit_override.email' => ['nullable', 'email', 'max:255'],
            'credit_override.password' => ['nullable', 'string', 'max:255'],
            'credit_override.reason' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'lines.*.quantity' => ['required', 'regex:/^\d+(?:\.\d{1,3})?\z/'],
            'lines.*.scale_barcode' => ['nullable', 'string', 'max:32'],
            'payments' => $isCredit ? ['nullable', 'array'] : ['required', 'array', 'min:1'],
            'payments.*.payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'payments.*.amount' => ['required', 'regex:/^\d+(?:\.\d{1,2})?\z/'],
            'payments.*.reference' => ['nullable', 'string', 'max:60'],
            'change_currency' => ['nullable', 'string', 'in:VES,USD'],
            'change_payment_method_id' => ['nullable', 'integer', 'exists:payment_methods,id'],
            'invoice_number' => ['nullable', 'string', 'max:40'],
            'control_number' => ['nullable', 'string', 'max:40'],
            'sold_at' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_id.required_without' => 'Debe seleccionar o registrar un cliente antes de confirmar la venta.',
            'customer.required_without' => 'Debe seleccionar o registrar un cliente antes de confirmar la venta.',
        ];
    }
}
