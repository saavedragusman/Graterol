<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * Vista raíz que se carga en la primera visita.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determina la versión actual de los assets.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props compartidas por defecto en cada página Inertia.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $company = app(CompanySettings::class);
        /** @var User|null $user */
        $user = $request->user();
        $rate = ExchangeRate::current();

        $permissions = [];
        if ($user !== null) {
            foreach (PermissionKey::cases() as $key) {
                if ($user->hasPermission($key->value)) {
                    $permissions[] = $key->value;
                }
            }
        }

        return [
            ...parent::share($request),
            // C6: identidad de la empresa desde settings; los colores van en el layout.
            'company' => [
                'name' => $company->name(),
                'rif' => $company->rif(),
                'fiscalAddress' => $company->fiscalAddress(),
                'logoUrl' => $company->logoUrl(),
            ],
            'auth' => [
                'user' => $user !== null ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'permissions' => $permissions,
                ] : null,
            ],
            'exchangeRate' => $rate !== null ? [
                'rate' => (string) $rate->rate,
                'effectiveAt' => $rate->effective_at->toIso8601String(),
            ] : null,
            'flash' => [
                'status' => fn (): ?string => is_string($status = $request->session()->get('status')) ? $status : null,
            ],
            'webPush' => [
                'vapidPublicKey' => config('services.webpush.vapid_public_key'),
            ],
        ];
    }
}
