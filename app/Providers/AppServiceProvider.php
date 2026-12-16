<?php

namespace App\Providers;

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Butchery\Models\ButcheryTemplate;
use App\Domain\Butchery\Policies\ButcheryOrderPolicy;
use App\Domain\Butchery\Policies\ButcheryTemplatePolicy;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Policies\ProductPolicy;
use App\Domain\Fiscal\Contracts\FiscalGateway;
use App\Domain\Fiscal\Gateways\ManualBookletFiscalGateway;
use App\Domain\Fiscal\Models\FiscalDocument;
use App\Domain\Fiscal\Policies\FiscalDocumentPolicy;
use App\Domain\Inventory\Models\Batch;
use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Policies\BatchPolicy;
use App\Domain\Inventory\Policies\InventoryCountPolicy;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Purchasing\Policies\PurchasePolicy;
use App\Domain\Purchasing\Policies\SupplierPolicy;
use App\Domain\Reports\Policies\ReportPolicy;
use App\Domain\Reports\Report;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\CustomerPayment;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Policies\CashSessionPolicy;
use App\Domain\Sales\Policies\CustomerPaymentPolicy;
use App\Domain\Sales\Policies\CustomerPolicy;
use App\Domain\Sales\Policies\SalePolicy;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\Policies\AuditLogPolicy;
use App\Domain\Settings\Policies\ExchangeRatePolicy;
use App\Domain\Settings\Policies\PaymentMethodPolicy;
use App\Domain\Settings\Policies\RolePolicy;
use App\Domain\Settings\Policies\UserPolicy;
use App\Models\User;
use App\Support\DisplayTimezone;
use App\Support\WebPush\MinishlinkWebPushSender;
use App\Support\WebPush\WebPushSender;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // C6: configuración de la empresa, leída una vez por request.
        $this->app->scoped(CompanySettings::class);
        // C7: adaptador fiscal activo para MVP (BR-25); en M8 se intercambia por el adaptador SENIAT.
        $this->app->bind(FiscalGateway::class, ManualBookletFiscalGateway::class);
        // C7: envío Web Push desacoplado de la implementación concreta.
        $this->app->bind(WebPushSender::class, MinishlinkWebPushSender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // C13/S11: se guarda en UTC; la oficina muestra siempre en Caracas.
        FilamentTimezone::set(DisplayTimezone::CARACAS);

        // C5 / W-7: corta el oráculo de credenciales del POS limitando por usuario autenticado.
        // 60/min sostiene una caja ocupada y frena el ensayo de contraseñas de supervisores.
        RateLimiter::for('pos', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user() !== null ? (string) $request->user()->getAuthIdentifier() : (string) $request->ip()));

        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Purchase::class, PurchasePolicy::class);
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(ButcheryTemplate::class, ButcheryTemplatePolicy::class);
        Gate::policy(ButcheryOrder::class, ButcheryOrderPolicy::class);
        Gate::policy(Batch::class, BatchPolicy::class);
        Gate::policy(InventoryCount::class, InventoryCountPolicy::class);
        Gate::policy(AuditLog::class, AuditLogPolicy::class);
        Gate::policy(ExchangeRate::class, ExchangeRatePolicy::class);
        Gate::policy(PaymentMethod::class, PaymentMethodPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(CustomerPayment::class, CustomerPaymentPolicy::class);
        Gate::policy(CashSession::class, CashSessionPolicy::class);
        Gate::policy(Sale::class, SalePolicy::class);
        Gate::policy(FiscalDocument::class, FiscalDocumentPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        // C14: reportes gerenciales de oficina (M6), solo con reports.view.
        Gate::policy(Report::class, ReportPolicy::class);
    }
}
