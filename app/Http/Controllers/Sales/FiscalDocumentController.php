<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Domain\Fiscal\Actions\RegisterManualInvoiceAction;
use App\Domain\Sales\Models\Sale;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreManualInvoiceRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * BR-25 (DEC-07 A): carga diferida del n.º de factura y n.º de control sobre una venta ya confirmada.
 */
class FiscalDocumentController extends Controller
{
    public function store(
        StoreManualInvoiceRequest $request,
        Sale $sale,
        RegisterManualInvoiceAction $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        try {
            $doc = $action->execute(
                sale: $sale,
                invoiceNumber: (string) $validated['invoice_number'],
                controlNumber: (string) $validated['control_number'],
                userId: $user->id,
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'fiscal_document' => [
                'id' => $doc->id,
                'invoice_number' => $doc->invoice_number,
                'control_number' => $doc->control_number,
                'is_duplicate_number' => $doc->is_duplicate_number,
                'is_contingency' => $doc->is_contingency,
                'status' => $doc->status->value,
            ],
        ], 201);
    }
}
