<?php

namespace App\Providers\Filament;

use App\Domain\Butchery\Models\ButcheryOrder;
use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Sales\Models\Sale;
use App\Domain\Settings\CompanySettings;
use App\Filament\Pages\Dashboard;
use App\Support\SidebarRate;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            // S2: tema de la oficina según docs/design.md §2.5 (compilado por Vite).
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Proporciones de escritorio alineadas con los prototipos (sidebar 240 px, contenedor 1680 px).
            ->sidebarWidth('15rem')
            ->maxContentWidth('erp-main-width')
            // Subtítulo opcional junto al logo (C6); vacío no se muestra.
            ->renderHook(
                PanelsRenderHook::TOPBAR_LOGO_AFTER,
                function (): HtmlString {
                    $subtitle = app(CompanySettings::class)->subtitle();

                    return new HtmlString($subtitle === null ? '' : '<span class="erp-brand-subtitle">'.e($subtitle).'</span>');
                },
            )
            // BR-02: tasa BCV vigente al pie del menú lateral. Hora y fecha en Caracas (C13).
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn () => view('filament.sidebar-rate', SidebarRate::forDisplay()),
            )
            // BR-02/C14: aviso superior visible (también en móvil) cuando falta la tasa BCV vigente.
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn () => auth()->check()
                    ? view('filament.exchange-rate-banner', SidebarRate::forDisplay())
                    : '',
            )
            // Avisos Web Push para recepciones pendientes (solo usuarios con purchasing.receive).
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn () => view('filament.push-toggle'),
            )
            // Control de timbre sonoro para notificaciones de base de datos (para todo usuario autenticado).
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn () => auth()->check() ? view('filament.notification-sound-toggle') : '',
            )
            // C6/S5: la marca de settings sobrescribe --brand y --accent también en el panel, igual que en la PWA.
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                function (): HtmlString {
                    $company = app(CompanySettings::class);

                    return new HtmlString(sprintf(
                        '<style>html:root { --brand: %s; --accent: %s; }</style>',
                        e($company->brandColor()),
                        e($company->accentColor()),
                    ));
                },
            )
            // C6: marca y paleta semántica de docs/design.md §2.5 leídas al arrancar el panel; nada del cliente en el código.
            ->colors(fn (CompanySettings $company): array => [
                'primary' => Color::hex($company->brandColor()),
                'accent' => Color::hex($company->accentColor()),
                'success' => Color::hex('#1E7A46'),
                'warning' => Color::hex('#B45309'),
                'info' => Color::hex('#1D4ED8'),
                'danger' => Color::hex($company->brandColor()),
                'gray' => Color::Stone,
            ])
            ->brandName(fn (CompanySettings $company): string => $company->name())
            ->brandLogo(fn (CompanySettings $company): ?string => $company->logoUrl())
            ->brandLogoHeight('2.75rem')
            ->favicon(fn (CompanySettings $company): ?string => $company->faviconUrl())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->navigationItems([
                NavigationItem::make('Abrir POS')
                    ->url('/pos')
                    ->icon('heroicon-o-calculator')
                    ->group('Ventas')
                    ->sort(1)
                    ->visible(fn (): bool => Gate::allows('create', Sale::class)),
                NavigationItem::make('Recepción con pesaje')
                    ->url('/purchasing/receipts')
                    ->icon('heroicon-o-truck')
                    ->group('Compras')
                    ->sort(2)
                    ->badge(
                        static function (): ?string {
                            $count = Purchase::where('status', 'draft')->count();

                            return $count > 0 ? (string) $count : null;
                        },
                        color: 'warning',
                    )
                    ->visible(fn (): bool => Gate::allows('receiveAny', Purchase::class)),
                NavigationItem::make('Despiece (piso)')
                    ->url('/butchery/orders')
                    ->icon('heroicon-o-scale')
                    ->group('Despiece')
                    ->sort(1)
                    ->visible(fn (): bool => Gate::allows('create', ButcheryOrder::class)),
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
