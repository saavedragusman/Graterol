<?php

declare(strict_types=1);

namespace App\Domain\Fiscal\Models;

use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Fiscal\Enums\FiscalDocumentType;
use App\Domain\Sales\Models\Sale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BR-25 / C7 / C12: documento fiscal asociado a una venta.
 *
 * @property FiscalDocumentType $document_type
 * @property FiscalDocumentStatus $status
 * @property CarbonImmutable $issued_at
 * @property ?CarbonImmutable $voided_at
 */
class FiscalDocument extends Model
{
    protected $fillable = [
        'sale_id',
        'document_type',
        'status',
        'invoice_number',
        'control_number',
        'is_duplicate_number',
        'is_contingency',
        'issued_at',
        'registered_by',
        'voided_at',
        'voided_by',
        'void_reason',
        'external_reference',
        'payload_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'document_type' => FiscalDocumentType::class,
            'status' => FiscalDocumentStatus::class,
            'is_duplicate_number' => 'boolean',
            'is_contingency' => 'boolean',
            'issued_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
            'payload_snapshot' => 'array',
        ];
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<User, $this> */
    public function registeredByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
