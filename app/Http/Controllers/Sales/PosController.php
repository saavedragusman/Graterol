<?php

declare(strict_types=1);

namespace App\Http\Controllers\Sales;

use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Queries\PosBootstrapBuilder;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * C3 / C14: orquestación del shell único del POS PWA (`/pos`) y snapshot JSON (`/pos/bootstrap`).
 */
class PosController extends Controller
{
    public function __construct(
        private readonly PosBootstrapBuilder $bootstrap,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('create', Sale::class);

        /** @var User $user */
        $user = $request->user();

        return Inertia::render('sales/PosWorkspace', [
            'bootstrap' => $this->bootstrap->build($user),
        ]);
    }

    public function bootstrap(Request $request): JsonResponse
    {
        Gate::authorize('create', Sale::class);

        /** @var User $user */
        $user = $request->user();

        return response()->json($this->bootstrap->build($user));
    }
}
