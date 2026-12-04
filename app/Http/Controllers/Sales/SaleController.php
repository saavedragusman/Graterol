<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\Actions\CreateSaleAction;
use App\Domain\Sales\Actions\SyncOfflineSalesAction;
use App\Domain\Sales\Exceptions\CreditLimitExceededException;
use App\Domain\Sales\Queries\PosBootstrapBuilder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreSaleRequest;
use App\Http\Requests\Sales\SyncOfflineSalesRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use RuntimeException;

/**
 * C3 / BR-18 a BR-26: registro de ventas online y sincronización idempotente offline.
 */
class SaleController extends Controller
{
    public function store(StoreSaleRequest $request, CreateSaleAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        try {
            $result = $action->execute($request->validated(), $user->id);
        } catch (CreditLimitExceededException $e) {
            return response()->json([
                'code' => 'credit_limit_exceeded',
                'message' => $e->getMessage(),
                'current_balance_usd' => $e->currentBalanceUsd->toInternalString(),
                'credit_limit_usd' => $e->creditLimitUsd->toInternalString(),
                'projected_balance_usd' => $e->projectedBalanceUsd->toInternalString(),
                'excess_usd' => $e->excessUsd->toInternalString(),
            ], 422);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'was_duplicate' => $result->wasDuplicate,
            'sale' => PosBootstrapBuilder::serializeSale($result->sale),
            'is_duplicate_invoice' => $result->fiscalDocument !== null && $result->fiscalDocument->is_duplicate_number,
        ], $result->wasDuplicate ? 200 : 201);
    }

    public function sync(SyncOfflineSalesRequest $request, SyncOfflineSalesAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        /** @var list<array<string, mixed>> $sales */
        $sales = $request->validated()['sales'];

        $results = $action->execute($sales, $user->id);

        return response()->json([
            'results' => $results,
        ]);
    }
}
