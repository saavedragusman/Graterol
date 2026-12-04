<?php

declare(strict_types=1);

namespace App\Http\Requests\Sales;

use App\Domain\Sales\Models\CashSession;
use Illuminate\Foundation\Http\FormRequest;

class OpenCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', CashSession::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'opening_amounts' => ['nullable', 'array'],
            'opening_amounts.*' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?\z/'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
