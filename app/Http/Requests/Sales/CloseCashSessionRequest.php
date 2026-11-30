<?php

declare(strict_types=1);

namespace App\Http\Requests\Sales;

use App\Domain\Sales\Models\CashSession;
use Illuminate\Foundation\Http\FormRequest;

class CloseCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var CashSession|null $session */
        $session = $this->route('cashSession');

        return $session !== null && ($this->user()?->can('close', $session) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'counted_amounts' => ['present', 'array'],
            'counted_amounts.*' => ['required', 'regex:/^\d+(?:\.\d{1,2})?\z/'],
            'notes' => ['nullable', 'string', 'max:500'],
            'has_pending_offline_sales' => ['nullable', 'boolean'],
        ];
    }
}
