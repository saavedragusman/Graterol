import { describe, expect, it } from 'vitest';
import { formatKg, formatPercent, formatPoints, normalizeDecimal } from '@/lib/format';

describe('formatKg', () => {
    it('muestra 2 decimales si el tercero es 0 y 3 si es distinto de 0', () => {
        expect(formatKg('20.000')).toBe('20,00');
        expect(formatKg(0.6)).toBe('0,60');
        expect(formatKg('18.45')).toBe('18,45');
        expect(formatKg('3.756')).toBe('3,756');
        expect(formatKg('1284.505')).toBe('1.284,505');
    });
});

describe('formatPoints', () => {
    it('usa el signo menos real y coma decimal', () => {
        expect(formatPoints('-0.25')).toBe('−0,25 pts');
    });

    it('antepone + a los positivos', () => {
        expect(formatPoints('2.5')).toBe('+2,5 pts');
    });

    it('no pone signo al cero', () => {
        expect(formatPoints('0')).toBe('0,0 pts');
        expect(formatPoints('-0.001')).toBe('0,0 pts');
    });
});

describe('normalizeDecimal', () => {
    it('cambia la coma por punto y elimina separadores de miles es-VE', () => {
        expect(normalizeDecimal('4,5')).toBe('4.5');
        expect(normalizeDecimal('4.5')).toBe('4.5');
        expect(normalizeDecimal('1.000,50')).toBe('1000.50');
        expect(normalizeDecimal('12.345,675')).toBe('12345.675');
    });
});

describe('formatPercent', () => {
    it('usa coma decimal, 2 decimales y espacio antes del %', () => {
        expect(formatPercent('99.00')).toBe('99,00 %');
        expect(formatPercent('2.5')).toBe('2,50 %');
        expect(formatPercent(100)).toBe('100,00 %');
    });
});
