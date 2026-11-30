<?php

declare(strict_types=1);

namespace App\Domain\Settings\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * BR-19 / BR-20 / BR-21 (DEC-03): métodos de pago configurables por instalación (C6).
 */
class PaymentMethod extends Model
{
    protected $fillable = [
        'code',
        'name',
        'currency',
        'is_cash',
        'requires_reference',
        'applies_igtf',
        'icon',
        'sort_order',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_cash' => 'boolean',
            'requires_reference' => 'boolean',
            'applies_igtf' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }
}
