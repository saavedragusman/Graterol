<?php

declare(strict_types=1);

namespace App\Http\Requests\Sales;

use App\Domain\Fiscal\Models\FiscalDocument;
use Illuminate\Foundation\Http\FormRequest;

class StoreManualInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', FiscalDocument::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'invoice_number' => ['required', 'string', 'max:40'],
            'control_number' => ['required', 'string', 'max:40'],
        ];
    }
}
