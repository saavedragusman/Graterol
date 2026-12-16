<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Settings\Models\ExchangeRate;
use App\Filament\Resources\ExchangeRateResource;
use App\Support\ValueObjects\Money;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * BR-02: estado y formato de la tasa BCV vigente para el menú lateral y el banner de oficina.
 * La vigencia usa la regla de días hábiles en Caracas (C13): lunes a viernes espera la tasa del
 * día actual; sábados y domingos acepta la del viernes. La acción manual se habilita solo por
 * Policy (`rates.manage`, C14).
 */
class SidebarRate
{
    /**
     * @return array{
     *     status: 'current'|'stale'|'missing',
     *     label: string,
     *     value: string,
     *     detail: string|null,
     *     pill: string,
     *     alertMessage: string|null,
     *     canManage: bool,
     *     manageUrl: string|null,
     * }
     */
    public static function forDisplay(?CarbonInterface $reference = null): array
    {
        $rate = ExchangeRate::current();
        $canManage = auth()->check() && Gate::allows('create', ExchangeRate::class);
        $manageUrl = $canManage
            ? (Filament::getCurrentPanel() !== null ? ExchangeRateResource::getUrl('index') : '/admin/exchange-rates')
            : null;

        if ($rate === null) {
            return [
                'status' => 'missing',
                'label' => 'Tasa BCV',
                'value' => 'Sin tasa registrada',
                'detail' => null,
                'pill' => 'Sin tasa BCV registrada',
                'alertMessage' => $canManage
                    ? 'No hay tasa BCV registrada. Regístrala manualmente.'
                    : 'No hay tasa BCV registrada. Avisa a administración para registrarla.',
                'canManage' => $canManage,
                'manageUrl' => $manageUrl,
            ];
        }

        $nowCaracas = ($reference !== null ? Carbon::instance($reference) : now())
            ->copy()
            ->setTimezone(DisplayTimezone::CARACAS);

        $at = $rate->effective_at->copy()->setTimezone(DisplayTimezone::CARACAS);
        $isToday = $at->isSameDay($nowCaracas);
        $isCurrent = $rate->isCurrent($nowCaracas);
        $dateLabel = $at->format('d/m');
        $value = Money::display((string) $rate->rate, 'VES');
        $source = $rate->source === 'automatic' ? 'Carga automática' : 'Carga manual';
        $time = $at->format('g:i').' '.($at->format('A') === 'AM' ? 'a. m.' : 'p. m.');

        $label = match (true) {
            $isToday => 'Tasa BCV de hoy',
            $isCurrent && $nowCaracas->isWeekend() => 'Tasa BCV vigente ('.$dateLabel.')',
            default => 'Tasa BCV del '.$dateLabel,
        };

        $missingPeriod = $nowCaracas->isWeekend() ? 'del viernes' : 'para hoy';

        return [
            'status' => $isCurrent ? 'current' : 'stale',
            'label' => $label,
            'value' => $value,
            'detail' => $source.' · '.$time,
            'pill' => 'Tasa BCV del '.$dateLabel.': '.$value,
            'alertMessage' => $isCurrent
                ? null
                : ($canManage
                    ? 'No hay tasa BCV '.$missingPeriod.'. Regístrala manualmente.'
                    : 'No hay tasa BCV '.$missingPeriod.'. Avisa a administración para actualizarla.'),
            'canManage' => $canManage,
            'manageUrl' => $manageUrl,
        ];
    }
}
