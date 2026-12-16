// Formato de presentación es-VE (docs/design.md §1.6). Solo muestra: el cálculo definitivo
// vive en el backend (C5).

const MINUS = '−';

const kgFormatter = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 3,
});

const pointsFormatter = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 1,
    maximumFractionDigits: 2,
});

const percentFormatter = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

const moneyFormatter = new Intl.NumberFormat('es-VE', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

/**
 * Monto monetario es-VE con 2 decimales (docs/design.md §1.6).
 * Con `currency`: "$ 1.284,50" (USD) o "Bs 4.246,12" (VES). Sin `currency`: "1.284,50".
 */
export function formatMoney(value: string | number, currency?: 'USD' | 'VES'): string {
    const numeric = Number(typeof value === 'string' ? value.trim().replace(',', '.') : value);
    const formatted = moneyFormatter.format(Math.abs(numeric));
    const isZero = Number(formatted.replace(/\./g, '').replace(',', '.')) === 0;
    const sign = !isZero && numeric < 0 ? MINUS : '';

    if (currency === 'USD') {
        return `${sign}$ ${formatted}`;
    }

    if (currency === 'VES') {
        return `${sign}Bs ${formatted}`;
    }

    return `${sign}${formatted}`;
}

/** Porcentaje es-VE con 2 decimales y espacio antes del %: "99,00 %". */
export function formatPercent(value: string | number): string {
    return `${percentFormatter.format(Number(value))} %`;
}

/** Kg con 2 decimales si el tercero es 0 ("20,00"), o 3 si es distinto de 0 ("3,756"). */
export function formatKg(value: string | number): string {
    return kgFormatter.format(Number(value));
}

/** Puntos con signo real: "−0,25 pts", "+2,5 pts", "0,0 pts". */
export function formatPoints(value: string | number): string {
    const number = Number(value);
    const text = pointsFormatter.format(Math.abs(number));
    const isZero = Number(text.replace(',', '.')) === 0;

    if (isZero) {
        return `${text} pts`;
    }

    return `${number < 0 ? MINUS : '+'}${text} pts`;
}

/** Los teclados es-VE escriben "4,5" o "1.000,50": se envía al servidor con punto y sin separador de miles. */
export function normalizeDecimal(value: string): string {
    const trimmed = value.trim();

    if (trimmed.includes(',')) {
        return trimmed.replace(/\./g, '').replace(',', '.');
    }

    return trimmed;
}

/** Zona de presentación fija (C13): se guarda en UTC y se muestra en Caracas. */
export const DISPLAY_TIMEZONE = 'America/Caracas';

const dateFormatter = new Intl.DateTimeFormat('es-VE', {
    timeZone: DISPLAY_TIMEZONE,
    weekday: 'long',
    day: 'numeric',
    month: 'long',
});

const timeFormatter = new Intl.DateTimeFormat('es-VE', {
    timeZone: DISPLAY_TIMEZONE,
    hour: 'numeric',
    minute: '2-digit',
    hour12: true,
});

function capitalize(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

/** Fecha en Caracas, estilo design.md §4: "Jueves 19 de noviembre". */
export function formatDate(value: string | Date): string {
    const text = dateFormatter.format(new Date(value)).replace(',', '');

    return capitalize(text);
}

const shortDateFormatter = new Intl.DateTimeFormat('es-VE', {
    timeZone: DISPLAY_TIMEZONE,
    day: '2-digit',
    month: '2-digit',
});

const DATE_ONLY_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

/** Hora en Caracas, estilo design.md §4: "7:30 a. m.". */
export function formatTime(value: string | Date): string {
    return timeFormatter.format(new Date(value)).replace(/\u202f|\u00a0/g, ' ');
}

/** Fecha corta dd/mm en America/Caracas (C13, BR-26 «Tasa del dd/mm»). */
export function formatShortDate(iso: string | Date): string {
    const date = typeof iso === 'string' && DATE_ONLY_PATTERN.test(iso.trim())
        ? new Date(`${iso.trim()}T12:00:00Z`)
        : new Date(iso);

    const parts = shortDateFormatter.formatToParts(date);
    const day = parts.find((part) => part.type === 'day')?.value.padStart(2, '0') ?? '';
    const month = parts.find((part) => part.type === 'month')?.value.padStart(2, '0') ?? '';

    return `${day}/${month}`;
}
