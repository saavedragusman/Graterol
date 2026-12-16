import type { PosExchangeRate } from './posTypes';

export type ExchangeRateFreshnessStatus = 'current' | 'stale' | 'missing';

export interface ExchangeRateFreshness {
    status: ExchangeRateFreshnessStatus;
    expectedDate: string;
    isWeekend: boolean;
}

const CARACAS_TZ = 'America/Caracas';

function caracasCalendarParts(now: Date): { year: number; month: number; day: number; weekday: string } {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: CARACAS_TZ,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        weekday: 'short',
    }).formatToParts(now);

    const valueOf = (type: string): string => parts.find((part) => part.type === type)?.value ?? '';

    return {
        year: Number(valueOf('year')),
        month: Number(valueOf('month')),
        day: Number(valueOf('day')),
        weekday: valueOf('weekday'),
    };
}

function formatUtcIsoDate(utcMs: number): string {
    const d = new Date(utcMs);
    const y = d.getUTCFullYear();
    const m = String(d.getUTCMonth() + 1).padStart(2, '0');
    const day = String(d.getUTCDate()).padStart(2, '0');

    return `${y}-${m}-${day}`;
}

/**
 * BR-02/C13: fecha hábil esperada en Caracas para la tasa BCV.
 * De lunes a viernes espera la tasa de hoy; sábados y domingos rige la del viernes.
 */
export function expectedBcvBusinessDateCaracas(now: Date = new Date()): { expectedDate: string; isWeekend: boolean } {
    const { year, month, day, weekday } = caracasCalendarParts(now);
    const dayStartUtc = Date.UTC(year, month - 1, day);
    const oneDayMs = 24 * 60 * 60 * 1000;

    if (weekday === 'Sat') {
        return { expectedDate: formatUtcIsoDate(dayStartUtc - oneDayMs), isWeekend: true };
    }

    if (weekday === 'Sun') {
        return { expectedDate: formatUtcIsoDate(dayStartUtc - 2 * oneDayMs), isWeekend: true };
    }

    return { expectedDate: formatUtcIsoDate(dayStartUtc), isWeekend: false };
}

/**
 * Evalúa si la tasa cargada en el POS está al día, desactualizada o ausente.
 * Funciona igual con conexión o sin conexión (BR-02/BR-26).
 */
export function evaluateExchangeRateFreshness(
    rate: PosExchangeRate | null,
    now: Date = new Date(),
): ExchangeRateFreshness {
    const { expectedDate, isWeekend } = expectedBcvBusinessDateCaracas(now);

    if (!rate || !rate.date) {
        return { status: 'missing', expectedDate, isWeekend };
    }

    return {
        status: rate.date >= expectedDate ? 'current' : 'stale',
        expectedDate,
        isWeekend,
    };
}
