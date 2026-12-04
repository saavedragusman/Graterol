<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\Actions\CloseCashSessionAction;
use App\Domain\Sales\Actions\OpenCashSessionAction;
use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Services\CashSessionExpectedCalculator;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\CloseCashSessionRequest;
use App\Http\Requests\Sales\OpenCashSessionRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use RuntimeException;

/**
 * C3 / BR-21: apertura, resumen esperado y cierre de sesión de caja desde el POS.
 */
class CashSessionController extends Controller
{
    public function store(OpenCashSessionRequest $request, OpenCashSessionAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        /** @var array<int, string> $openingAmounts */
        $openingAmounts = [];
        foreach ((array) ($validated['opening_amounts'] ?? []) as $methodId => $amount) {
            if ($amount !== null && $amount !== '') {
                $openingAmounts[(int) $methodId] = (string) $amount;
            }
        }

        try {
            $session = $action->execute($user->id, $openingAmounts, $validated['notes'] ?? null);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $session->id,
            'status' => $session->status->value,
            'opened_at' => $session->opened_at->toIso8601String(),
        ], 201);
    }

    public function summary(Request $request, CashSessionExpectedCalculator $calculator): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $session = CashSession::query()
            ->where('user_id', $user->id)
            ->where('status', CashSessionStatus::Open->value)
            ->first();

        if ($session === null) {
            return response()->json(['cash_session' => null, 'expected' => []]);
        }

        Gate::authorize('view', $session);

        return response()->json([
            'cash_session' => [
                'id' => $session->id,
                'status' => $session->status->value,
                'opened_at' => $session->opened_at->toIso8601String(),
            ],
            'expected' => $calculator->calculate($session),
        ]);
    }

    public function close(
        CloseCashSessionRequest $request,
        CashSession $cashSession,
        CloseCashSessionAction $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();

        /** @var array<int, string> $countedAmounts */
        $countedAmounts = [];
        foreach ((array) $validated['counted_amounts'] as $methodId => $amount) {
            $countedAmounts[(int) $methodId] = (string) $amount;
        }

        try {
            $closed = $action->execute(
                cashSession: $cashSession,
                closedByUserId: $user->id,
                countedAmounts: $countedAmounts,
                notes: $validated['notes'] ?? null,
                hasPendingOfflineSales: (bool) ($validated['has_pending_offline_sales'] ?? false),
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $closed->id,
            'status' => $closed->status->value,
            'closed_at' => $closed->closed_at?->toIso8601String(),
            'counts' => $closed->counts->map(fn ($c): array => [
                'payment_method_id' => $c->payment_method_id,
                'payment_method_name' => $c->paymentMethod !== null ? $c->paymentMethod->name : '',
                'currency' => $c->currency,
                'opening_amount' => (string) $c->opening_amount,
                'expected_amount' => (string) $c->expected_amount,
                'counted_amount' => (string) $c->counted_amount,
                'difference_amount' => (string) $c->difference_amount,
            ])->values()->all(),
        ]);
    }
}
