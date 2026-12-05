<?php

declare(strict_types=1);

namespace App\Domain\Reports\Data;

use App\Support\DisplayTimezone;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use InvalidArgumentException;

/**
 * C13: la oficina elige fechas en America/Caracas y la consulta se hace en UTC
 * con límite superior exclusivo —[fromUtc, toExclusiveUtc)— para que un
 * movimiento de las 23:59 locales nunca quede fuera ni se cuente dos veces.
 */
final class DateRange
{
    private function __construct(
        public readonly CarbonImmutable $fromUtc,
        public readonly CarbonImmutable $toExclusiveUtc,
        public readonly CarbonImmutable $fromLocal,
        public readonly CarbonImmutable $toLocal,
    ) {}

    /**
     * Rango inclusivo de fechas locales (AAAA-MM-DD), ambas incluidas.
     */
    public static function forLocalDates(string $fromDate, string $toDate): self
    {
        $from = self::parseLocalDate($fromDate);
        $to = self::parseLocalDate($toDate);

        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException(
                "El rango de fechas está invertido: «{$fromDate}» es posterior a «{$toDate}»."
            );
        }

        return new self(
            fromUtc: $from->setTimezone('UTC'),
            toExclusiveUtc: $to->addDay()->setTimezone('UTC'),
            fromLocal: $from,
            toLocal: $to,
        );
    }

    /**
     * Resuelve un preset de período. «Este mes» es el mes en curso hasta hoy;
     * el rango personalizado exige ambas fechas (si faltan, se usa hoy).
     */
    public static function forPeriod(
        ReportPeriod $period,
        ?CarbonImmutable $now = null,
        ?string $customFrom = null,
        ?string $customTo = null,
    ): self {
        $today = ($now ?? CarbonImmutable::now())
            ->setTimezone(DisplayTimezone::CARACAS)
            ->startOfDay()
            ->format('Y-m-d');

        return match ($period) {
            ReportPeriod::Today => self::forLocalDates($today, $today),
            ReportPeriod::Last7Days => self::forLocalDates(
                CarbonImmutable::parse($today, DisplayTimezone::CARACAS)->subDays(6)->format('Y-m-d'),
                $today,
            ),
            ReportPeriod::ThisMonth => self::forLocalDates(
                CarbonImmutable::parse($today, DisplayTimezone::CARACAS)->startOfMonth()->format('Y-m-d'),
                $today,
            ),
            ReportPeriod::Custom => self::forLocalDates($customFrom ?? $today, $customTo ?? $today),
        };
    }

    public function fromLocalDate(): string
    {
        return $this->fromLocal->format('Y-m-d');
    }

    public function toLocalDate(): string
    {
        return $this->toLocal->format('Y-m-d');
    }

    /** Texto de pantalla del rango ya resuelto («04/12/2026» o «01/12/2026 al 04/12/2026»). */
    public function label(): string
    {
        if ($this->fromLocalDate() === $this->toLocalDate()) {
            return $this->fromLocal->format('d/m/Y');
        }

        return $this->fromLocal->format('d/m/Y').' al '.$this->toLocal->format('d/m/Y');
    }

    private static function parseLocalDate(string $value): CarbonImmutable
    {
        $trimmed = trim($value);

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, DisplayTimezone::CARACAS);
        } catch (InvalidFormatException) {
            $date = null;
        }

        // Carbon rueda fechas imposibles (2026-02-30 → 2026-03-02): se compara el texto.
        if ($date === null || $date->format('Y-m-d') !== $trimmed) {
            throw new InvalidArgumentException(
                "Fecha inválida: «{$value}». Se espera una fecha de calendario en formato AAAA-MM-DD."
            );
        }

        return $date;
    }
}
