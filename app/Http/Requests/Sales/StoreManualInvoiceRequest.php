<?php

declare(strict_types=1);

namespace App\Http\Requests\Sales;

use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Sales\Models\Sale;
use Illuminate\Foundation\Http\FormRequest;

class StoreManualInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        /** @var Sale|null $sale */
        $sale = $this->route('sale');

        return $user !== null
            && $sale !== null
            && $user->can('create', FiscalDocument::class)
            && $user->can('view', $sale);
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
