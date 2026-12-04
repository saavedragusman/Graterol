<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreCustomerRequest;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * BR-23: alta rápida de cliente desde el mostrador del POS.
 */
class CustomerController extends Controller
{
    public function store(StoreCustomerRequest $request, UpsertCustomerAction $action): JsonResponse
    {
        try {
            $customer = $action->execute($request->validated());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'type' => $customer->type->value,
                'document_id' => $customer->document_id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'address' => $customer->address,
            ],
        ], 201);
    }
}
