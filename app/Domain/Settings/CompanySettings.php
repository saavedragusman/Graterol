<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Settings\Models\Setting;
use Illuminate\Support\Facades\Storage;

/**
 * C6: identidad de la empresa y parámetros del cliente, leídos de settings.
 * Se registra como instancia por request: una sola consulta aunque el panel
 * y la PWA lean varios valores. Sin configuración se usan los valores neutros
 * del producto (docs/design.md §2.4), nunca los de un cliente.
 */
class CompanySettings
{
    public const NAME = 'company.name';

    // Texto libre bajo el nombre (p. ej. ciudad o sede); opcional.
    public const SUBTITLE = 'company.subtitle';

    // C6 / BR-22: datos fiscales de la empresa para el recibo del POS y comprobantes.
    public const RIF = 'company.rif';

    public const FISCAL_ADDRESS = 'company.fiscal_address';

    public const LOGO_PATH = 'company.logo_path';

    public const FAVICON_PATH = 'company.favicon_path';

    public const BRAND_COLOR = 'company.brand_color';

    public const ACCENT_COLOR = 'company.accent_color';

    // BR-05: alícuota de charcutería, [abierto] con 16 % por defecto.
    public const CHARCUTERIA_VAT_RATE = 'catalog.charcuteria_vat_rate';

    // BR-11 (DEC-05/DEC-06): umbral global de desviación del despiece, en puntos.
    public const DEVIATION_THRESHOLD_PERCENT = 'butchery.deviation_threshold_percent';

    // S10: moneda que los formularios y Actions de compras y precios usan como valor inicial.
    public const DEFAULT_CURRENCY = 'catalog.default_currency';

    // M5 (BR-20, DEC-06): IGTF desactivado por defecto.
    public const IGTF_ENABLED = 'sales.igtf_enabled';

    public const IGTF_RATE = 'sales.igtf_rate';

    // M5 (BR-18, DEC-02): prefijo de 2 dígitos para etiquetas EAN-13 de balanza.
    public const SCALE_EAN13_PREFIX = 'pos.scale_ean13_prefix';

    // M5 (BR-25, DEC-07): factura manual opcional por defecto.
    public const REQUIRE_MANUAL_INVOICE = 'fiscal.require_manual_invoice_on_sale';

    // M5b (DEC-12): ventana de sanidad de `sold_at` en el registro de ventas.
    public const SOLD_AT_MAX_AGE_DAYS = 'sales.sold_at_max_age_days';

    public const SOLD_AT_CLOCK_TOLERANCE_MINUTES = 'sales.sold_at_clock_tolerance_minutes';

    /** @var list<string> */
    public const CURRENCIES = ['USD', 'VES'];

    public const DEFAULT_NAME = 'ERP';

    public const DEFAULT_BRAND_COLOR = '#A51016';

    public const DEFAULT_ACCENT_COLOR = '#F6B01A';

    public const DEFAULT_CHARCUTERIA_VAT_RATE = '16.00';

    public const DEFAULT_DEVIATION_THRESHOLD_PERCENT = '2.00';

    public const DEFAULT_CURRENCY_VALUE = 'USD';

    public const DEFAULT_IGTF_ENABLED = 'false';

    public const DEFAULT_IGTF_RATE = '3.00';

    public const DEFAULT_SCALE_EAN13_PREFIX = '20';

    public const DEFAULT_REQUIRE_MANUAL_INVOICE = 'false';

    // DEC-09 (enmendada) fijó estos valores; DEC-12 los deja configurables sin cambiar el comportamiento.
    public const DEFAULT_SOLD_AT_MAX_AGE_DAYS = 7;

    public const DEFAULT_SOLD_AT_CLOCK_TOLERANCE_MINUTES = 5;

    /**
     * Límites técnicos de sanidad —no regla de negocio—: la antigüedad nunca es cero (rechazaría
     * toda venta fechada antes de este instante) ni supera un año, que ya desborda cualquier
     * sincronización offline razonable; la tolerancia admite desde 0 minutos (reloj exacto) hasta
     * dos horas de adelanto de reloj, muy por encima de cualquier desfase real de un POS.
     */
    public const SOLD_AT_MAX_AGE_DAYS_LIMIT = 365;

    public const SOLD_AT_CLOCK_TOLERANCE_MINUTES_LIMIT = 120;

    public const LOGO_DIRECTORY = 'branding';

    // \z y no $: $ acepta un salto de línea final.
    public const HEX_COLOR_PATTERN = '/^#[0-9A-Fa-f]{6}\z/';

    /** @var list<string> */
    public const KEYS = [
        self::NAME,
        self::SUBTITLE,
        self::RIF,
        self::FISCAL_ADDRESS,
        self::LOGO_PATH,
        self::FAVICON_PATH,
        self::BRAND_COLOR,
        self::ACCENT_COLOR,
        self::CHARCUTERIA_VAT_RATE,
        self::DEVIATION_THRESHOLD_PERCENT,
        self::DEFAULT_CURRENCY,
        self::IGTF_ENABLED,
        self::IGTF_RATE,
        self::SCALE_EAN13_PREFIX,
        self::REQUIRE_MANUAL_INVOICE,
        self::SOLD_AT_MAX_AGE_DAYS,
        self::SOLD_AT_CLOCK_TOLERANCE_MINUTES,
    ];

    /** @var array<string, string>|null */
    private ?array $values = null;

    public function name(): string
    {
        return $this->get(self::NAME) ?? self::DEFAULT_NAME;
    }

    public function subtitle(): ?string
    {
        return $this->get(self::SUBTITLE);
    }

    public function rif(): ?string
    {
        return $this->get(self::RIF);
    }

    public function fiscalAddress(): ?string
    {
        return $this->get(self::FISCAL_ADDRESS);
    }

    public function igtfEnabled(): bool
    {
        return $this->get(self::IGTF_ENABLED) === 'true';
    }

    public function igtfRate(): string
    {
        return $this->get(self::IGTF_RATE) ?? self::DEFAULT_IGTF_RATE;
    }

    public function scaleEan13Prefix(): string
    {
        $prefix = $this->get(self::SCALE_EAN13_PREFIX);

        return $prefix !== null && preg_match('/^\d{2}\z/', $prefix) === 1
            ? $prefix
            : self::DEFAULT_SCALE_EAN13_PREFIX;
    }

    public function requireManualInvoiceOnSale(): bool
    {
        return $this->get(self::REQUIRE_MANUAL_INVOICE) === 'true';
    }

    /** DEC-12: antigüedad máxima de `sold_at` en días, 7 por defecto. */
    public function soldAtMaxAgeDays(): int
    {
        return $this->boundedInt(
            self::SOLD_AT_MAX_AGE_DAYS,
            1,
            self::SOLD_AT_MAX_AGE_DAYS_LIMIT,
            self::DEFAULT_SOLD_AT_MAX_AGE_DAYS,
        );
    }

    /** DEC-12: tolerancia de reloj de `sold_at` en minutos, 5 por defecto. */
    public function soldAtClockToleranceMinutes(): int
    {
        return $this->boundedInt(
            self::SOLD_AT_CLOCK_TOLERANCE_MINUTES,
            0,
            self::SOLD_AT_CLOCK_TOLERANCE_MINUTES_LIMIT,
            self::DEFAULT_SOLD_AT_CLOCK_TOLERANCE_MINUTES,
        );
    }

    public function brandColor(): string
    {
        return $this->color(self::BRAND_COLOR, self::DEFAULT_BRAND_COLOR);
    }

    public function accentColor(): string
    {
        return $this->color(self::ACCENT_COLOR, self::DEFAULT_ACCENT_COLOR);
    }

    public function logoPath(): ?string
    {
        return $this->get(self::LOGO_PATH);
    }

    public function faviconPath(): ?string
    {
        return $this->get(self::FAVICON_PATH);
    }

    public function logoUrl(): ?string
    {
        return $this->publicUrl($this->logoPath());
    }

    public function faviconUrl(): ?string
    {
        return $this->publicUrl($this->faviconPath());
    }

    public function charcuteriaVatRate(): string
    {
        return $this->get(self::CHARCUTERIA_VAT_RATE) ?? self::DEFAULT_CHARCUTERIA_VAT_RATE;
    }

    public function deviationThresholdPercent(): string
    {
        return $this->get(self::DEVIATION_THRESHOLD_PERCENT) ?? self::DEFAULT_DEVIATION_THRESHOLD_PERCENT;
    }

    /**
     * Si la fila se escribió fuera de UpdateSettingsAction con otro valor, se usa USD.
     */
    public function defaultCurrency(): string
    {
        $value = $this->get(self::DEFAULT_CURRENCY);

        return in_array($value, self::CURRENCIES, true) ? $value : self::DEFAULT_CURRENCY_VALUE;
    }

    /**
     * Valores para la pantalla de configuración.
     *
     * @return array<string, string|null>
     */
    public function toFormState(): array
    {
        return [
            self::NAME => $this->get(self::NAME),
            self::SUBTITLE => $this->subtitle(),
            self::RIF => $this->rif(),
            self::FISCAL_ADDRESS => $this->fiscalAddress(),
            self::LOGO_PATH => $this->logoPath(),
            self::FAVICON_PATH => $this->faviconPath(),
            self::BRAND_COLOR => $this->brandColor(),
            self::ACCENT_COLOR => $this->accentColor(),
            self::CHARCUTERIA_VAT_RATE => $this->charcuteriaVatRate(),
            self::DEVIATION_THRESHOLD_PERCENT => $this->deviationThresholdPercent(),
            self::DEFAULT_CURRENCY => $this->defaultCurrency(),
            self::IGTF_ENABLED => $this->igtfEnabled() ? 'true' : 'false',
            self::IGTF_RATE => $this->igtfRate(),
            self::SCALE_EAN13_PREFIX => $this->scaleEan13Prefix(),
            self::REQUIRE_MANUAL_INVOICE => $this->requireManualInvoiceOnSale() ? 'true' : 'false',
            self::SOLD_AT_MAX_AGE_DAYS => (string) $this->soldAtMaxAgeDays(),
            self::SOLD_AT_CLOCK_TOLERANCE_MINUTES => (string) $this->soldAtClockToleranceMinutes(),
        ];
    }

    private function get(string $key): ?string
    {
        $this->values ??= Setting::whereIn('key', self::KEYS)->pluck('value', 'key')->all();

        $value = $this->values[$key] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * El color termina en CSS del layout y en la paleta del panel: si la fila
     * no tiene formato #RRGGBB (escrita fuera de UpdateSettingsAction), se usa el valor por defecto.
     */
    /**
     * Entero dentro de rango; una fila escrita fuera de UpdateSettingsAction con otro contenido
     * (texto, negativo, fuera de límites) usa el valor por defecto.
     */
    private function boundedInt(string $key, int $min, int $max, int $default): int
    {
        $value = $this->get($key);

        if ($value === null || preg_match('/^\d{1,4}\z/', $value) !== 1) {
            return $default;
        }

        $number = (int) $value;

        return $number >= $min && $number <= $max ? $number : $default;
    }

    private function color(string $key, string $default): string
    {
        $value = $this->get($key);

        return $value !== null && preg_match(self::HEX_COLOR_PATTERN, $value) === 1 ? $value : $default;
    }

    private function publicUrl(?string $path): ?string
    {
        return $path === null ? null : Storage::disk('public')->url($path);
    }
}
