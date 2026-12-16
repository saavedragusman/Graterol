<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\Actions\UpsertCustomerAction;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreCustomerRequest;
use App\Support\ValueObjects\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * BR-23 / BR-29 / BR-32: alta rápida de cliente y consulta en línea de saldo de crédito desde el POS.
 */
class CustomerController extends Controller
{
    /**
     * BR-23 / BR-29: búsqueda en línea de clientes activos para el POS cuando el catálogo
     * supera el límite de precarga local (250 clientes).
     */
    public function search(Request $request, CustomerReceivablesQuery $receivables): JsonResponse
    {
        Gate::authorize('viewAny', Customer::class);

        $term = trim((string) $request->query('q', ''));
        if ($term === '') {
            return response()->json(['customers' => []]);
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
        $like = "%{$escaped}%";

        $customers = Customer::query()
            ->where('is_active', true)
            ->where(function ($query) use ($like): void {
                $query->where('name', 'ilike', $like)
                    ->orWhere('document_id', 'ilike', $like);
            })
            ->orderBy('name')
            ->limit(25)
            ->get();

        $summaries = $receivables->summaryForCustomers($customers->pluck('id')->all());

        return response()->json([
            'customers' => $customers->map(function (Customer $customer) use ($summaries): array {
                $summary = $summaries[$customer->id] ?? [
                    'balance_usd' => '0.00',
                    'overdue_usd' => '0.00',
                    'overdue_count' => 0,
                ];

                return [
                    'id' => $customer->id,
                    'type' => $customer->type->value,
                    'document_id' => $customer->document_id,
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'address' => $customer->address,
                    'credit_authorized' => (bool) $customer->credit_authorized,
                    'credit_limit_usd' => $customer->credit_limit_usd !== null ? (string) $customer->credit_limit_usd : null,
                    'credit_term_days' => (int) $customer->credit_term_days,
                    'credit_balance_usd' => $summary['balance_usd'],
                    'overdue_amount_usd' => $summary['overdue_usd'],
                    'overdue_count' => $summary['overdue_count'],
                ];
            })->values()->all(),
        ]);
    }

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
                'credit_authorized' => (bool) $customer->credit_authorized,
                'credit_limit_usd' => $customer->credit_limit_usd !== null ? (string) $customer->credit_limit_usd : null,
                'credit_term_days' => (int) $customer->credit_term_days,
                'credit_balance_usd' => '0.00',
                'overdue_amount_usd' => '0.00',
                'overdue_count' => 0,
            ],
        ], 201);
    }

    public function receivables(Customer $customer, CustomerReceivablesQuery $receivables): JsonResponse
    {
        // C14 / DEC-07: la lectura del saldo se autoriza con la Policy del propio Customer;
        // el cajero con pos.sell conserva el acceso que ya tenía (CustomerPolicy::view delega en viewAny).
        Gate::authorize('view', $customer);

        $summary = $receivables->summaryForCustomers([$customer->id])[$customer->id] ?? [
            'balance_usd' => '0.00',
            'overdue_usd' => '0.00',
            'overdue_count' => 0,
        ];

        $balance = Money::fromString($summary['balance_usd']);
        $limit = $customer->credit_limit_usd !== null
            ? Money::fromString((string) $customer->credit_limit_usd)
            : null;

        $available = null;
        if ($customer->credit_authorized && $limit !== null) {
            $diff = $limit->sub($balance);
            $available = ($diff->isNegative() ? Money::zero() : $diff)->toInternalString();
        }

        return response()->json([
            'customer_id' => $customer->id,
            'credit_authorized' => (bool) $customer->credit_authorized,
            'credit_limit_usd' => $limit?->toInternalString(),
            'credit_term_days' => (int) $customer->credit_term_days,
            'credit_balance_usd' => $balance->toInternalString(),
            'credit_available_usd' => $available,
            'overdue_amount_usd' => $summary['overdue_usd'],
            'overdue_count' => $summary['overdue_count'],
        ]);
    }
}
