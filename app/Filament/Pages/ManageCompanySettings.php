<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use UnitEnum;

/**
 * M1 / C6: identidad de la empresa, IVA de charcutería, moneda por defecto y umbral de despiece, editables desde la oficina.
 * La regla y la auditoría viven en UpdateSettingsAction; aquí solo se valida la forma.
 *
 * @property-read Schema $form
 */
class ManageCompanySettings extends Page
{
    /** Formulario => clave en settings. */
    private const FIELDS = [
        'name' => CompanySettings::NAME,
        'subtitle' => CompanySettings::SUBTITLE,
        'rif' => CompanySettings::RIF,
        'fiscal_address' => CompanySettings::FISCAL_ADDRESS,
        'logo_path' => CompanySettings::LOGO_PATH,
        'favicon_path' => CompanySettings::FAVICON_PATH,
        'brand_color' => CompanySettings::BRAND_COLOR,
        'accent_color' => CompanySettings::ACCENT_COLOR,
        'charcuteria_vat_rate' => CompanySettings::CHARCUTERIA_VAT_RATE,
        'igtf_enabled' => CompanySettings::IGTF_ENABLED,
        'igtf_rate' => CompanySettings::IGTF_RATE,
        'deviation_threshold_percent' => CompanySettings::DEVIATION_THRESHOLD_PERCENT,
        'default_currency' => CompanySettings::DEFAULT_CURRENCY,
        'scale_ean13_prefix' => CompanySettings::SCALE_EAN13_PREFIX,
        'require_manual_invoice_on_sale' => CompanySettings::REQUIRE_MANUAL_INVOICE,
        'sold_at_max_age_days' => CompanySettings::SOLD_AT_MAX_AGE_DAYS,
        'sold_at_clock_tolerance_minutes' => CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES,
    ];

    /** @var list<string> */
    private const BOOLEAN_FIELDS = [
        'igtf_enabled',
        'require_manual_invoice_on_sale',
    ];

    protected string $view = 'filament.pages.manage-company-settings';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?string $navigationLabel = 'General';

    protected static ?string $title = 'Configuración general';

    protected static ?string $slug = 'configuracion/general';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->hasPermission(PermissionKey::SettingsManage->value);
    }

    public function mount(): void
    {
        $state = app(CompanySettings::class)->toFormState();
        $filled = [];

        foreach (self::FIELDS as $field => $key) {
            $filled[$field] = in_array($field, self::BOOLEAN_FIELDS, true)
                ? $state[$key] === 'true'
                : $state[$key];
        }

        $this->form->fill($filled);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Grid::make(['default' => 1, 'xl' => 2])
                        ->schema([
                            Section::make('Identidad')
                                ->description('Nombre, datos fiscales, logo y colores para la oficina y la PWA.')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextInput::make('name')
                                        ->label('Nombre comercial')
                                        ->required()
                                        ->maxLength(100),
                                    TextInput::make('rif')
                                        ->label('RIF (opcional)')
                                        ->helperText('Se muestra en el encabezado del recibo.')
                                        ->placeholder('J-12345678-9')
                                        ->maxLength(30),
                                    TextInput::make('subtitle')
                                        ->label('Subtítulo (opcional)')
                                        ->helperText('Junto al logo, p. ej. ciudad o sede.')
                                        ->maxLength(100),
                                    TextInput::make('fiscal_address')
                                        ->label('Dirección fiscal (opcional)')
                                        ->helperText('Para encabezados y recibos del POS.')
                                        ->maxLength(255),
                                    FileUpload::make('logo_path')
                                        ->label('Logo')
                                        ->image()
                                        ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                                        ->maxSize(1024)
                                        ->disk('public')
                                        ->directory(CompanySettings::LOGO_DIRECTORY)
                                        ->visibility('public'),
                                    FileUpload::make('favicon_path')
                                        ->label('Favicon')
                                        ->image()
                                        ->acceptedFileTypes(['image/png', 'image/x-icon', 'image/vnd.microsoft.icon'])
                                        ->maxSize(256)
                                        ->disk('public')
                                        ->directory(CompanySettings::LOGO_DIRECTORY)
                                        ->visibility('public'),
                                    ColorPicker::make('brand_color')
                                        ->label('Color de marca')
                                        ->helperText('Navegación activa, encabezados y botón primario.')
                                        ->required()
                                        ->regex(CompanySettings::HEX_COLOR_PATTERN),
                                    ColorPicker::make('accent_color')
                                        ->label('Color de acción')
                                        ->helperText('Solo para «Vender», «Cobrar» y «Confirmar».')
                                        ->required()
                                        ->regex(CompanySettings::HEX_COLOR_PATTERN),
                                ]),
                            Group::make([
                                Section::make('Impuestos')
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->schema([
                                        TextInput::make('charcuteria_vat_rate')
                                            ->label('IVA de charcutería (%)')
                                            ->helperText('Valor por defecto para productos nuevos de charcutería.')
                                            ->required()
                                            ->rule(self::percentRule()),
                                        TextInput::make('igtf_rate')
                                            ->label('Alícuota de IGTF (%)')
                                            ->helperText('Cuando el IGTF está activo (defecto 3 %).')
                                            ->required()
                                            ->rule(self::percentRule()),
                                        Toggle::make('igtf_enabled')
                                            ->label('Activar IGTF')
                                            ->helperText('Aplica IGTF sobre pagos en divisas con métodos marcados.')
                                            ->columnSpanFull(),
                                    ]),
                                Section::make('Punto de venta y facturación')
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->schema([
                                        TextInput::make('scale_ean13_prefix')
                                            ->label('Prefijo EAN-13 de balanza')
                                            ->helperText('Dos dígitos iniciales de la etiqueta de peso (por defecto 20).')
                                            ->required()
                                            ->regex('/^\d{2}\z/'),
                                        Toggle::make('require_manual_invoice_on_sale')
                                            ->label('Exigir factura manual al cobrar')
                                            ->helperText('Desactivado por defecto: el n.º de talonario es opcional.'),
                                        TextInput::make('sold_at_max_age_days')
                                            ->label('Antigüedad máxima de la venta (días)')
                                            ->helperText('Hasta cuántos días atrás puede fecharse una venta (por defecto 7).')
                                            ->required()
                                            ->integer()
                                            ->minValue(1)
                                            ->maxValue(CompanySettings::SOLD_AT_MAX_AGE_DAYS_LIMIT),
                                        TextInput::make('sold_at_clock_tolerance_minutes')
                                            ->label('Tolerancia de reloj (minutos)')
                                            ->helperText('Adelanto de reloj aceptado sin rechazar la venta (por defecto 5).')
                                            ->required()
                                            ->integer()
                                            ->minValue(0)
                                            ->maxValue(CompanySettings::SOLD_AT_CLOCK_TOLERANCE_MINUTES_LIMIT),
                                    ]),
                                Section::make('Monedas y despiece')
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->schema([
                                        Select::make('default_currency')
                                            ->label('Moneda por defecto')
                                            ->helperText('Preseleccionada en compras y precios.')
                                            ->options(['USD' => 'Dólares (USD)', 'VES' => 'Bolívares (Bs)'])
                                            ->required()
                                            ->in(CompanySettings::CURRENCIES),
                                        TextInput::make('deviation_threshold_percent')
                                            ->label('Umbral de desviación (puntos)')
                                            ->helperText('Alerta de rendimiento frente a la plantilla de despiece.')
                                            ->required()
                                            ->rule(self::percentRule()),
                                    ]),
                            ]),
                        ]),
                ])
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Guardar')
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    private static function percentRule(): Closure
    {
        return fn () => function (string $attribute, mixed $value, Closure $fail) {
            if (UpdateSettingsAction::normalizePercent(is_string($value) ? $value : null) === null) {
                $fail('Debe ser un número entre 0 y 100, con hasta dos decimales.');
            }
        };
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $current = app(CompanySettings::class)->toFormState();

        $values = [];
        foreach (self::FIELDS as $field => $key) {
            $raw = $state[$field] ?? null;

            if (in_array($field, self::BOOLEAN_FIELDS, true)) {
                $serialized = $raw ? 'true' : 'false';
            } elseif (is_int($raw)) {
                // Un campo `integer()` emite int (NumberStateCast); settings guarda texto.
                $serialized = (string) $raw;
            } else {
                $serialized = is_string($raw) && $raw !== '' ? $raw : null;
            }

            if ($serialized === $current[$key]) {
                continue;
            }

            $values[$key] = $serialized;
        }

        if ($values !== []) {
            try {
                app(UpdateSettingsAction::class)->execute($values, Auth::id());
            } catch (InvalidArgumentException $e) {
                Notification::make()->danger()->title($e->getMessage())->send();

                return;
            }
        }

        Notification::make()->success()->title('Configuración guardada')->send();
    }
}
