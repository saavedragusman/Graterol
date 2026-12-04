import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { PosCompanyInfo, PosSaleDto } from '@/lib/posTypes';
import SaleReceipt from '@/pages/sales/SaleReceipt.vue';

const company: PosCompanyInfo = {
    name: 'Distribuidora Demo, C.A.',
    rif: 'J-31001116-8',
    fiscal_address: 'Av. Principal Local 1, Valera',
    logo_url: null,
};

const sampleSale: PosSaleDto = {
    id: 10,
    code: 'V-0010',
    client_uuid: '00000000-0000-4000-8000-000000000010',
    status: 'confirmed',
    price_list: 'detail',
    payment_condition: 'cash',
    exchange_rate: '200.00',
    exchange_rate_date: '2026-11-30',
    exempt_subtotal_ves: '1600.00',
    exempt_subtotal_usd: '8.00',
    taxable_subtotal_ves: '2000.00',
    taxable_subtotal_usd: '10.00',
    tax_total_ves: '320.00',
    tax_total_usd: '1.60',
    tax_breakdown: [
        { rate: '16.00', base_ves: '2000.00', tax_ves: '320.00', base_usd: '10.00', tax_usd: '1.60' },
    ],
    igtf_rate: '0.00',
    igtf_base_ves: '0.00',
    igtf_amount_ves: '0.00',
    igtf_amount_usd: '0.00',
    total_ves: '3920.00',
    total_usd: '19.60',
    paid_total_ves: '4000.00',
    change_amount: '80.00',
    change_currency: 'VES',
    change_equivalent_ves: '80.00',
    change_equivalent_usd: '0.40',
    created_offline: false,
    has_sync_discrepancy: false,
    needs_inventory_adjustment: false,
    sold_at: '2026-11-30T19:15:00Z',
    cashier_name: 'Ana Cajera',
    customer: {
        id: 1,
        type: 'taxpayer',
        document_id: 'J-30112233-4',
        name: 'Restaurante Demo, C.A.',
        address: 'Valera',
    },
    fiscal_document: null,
    lines: [
        {
            id: 1,
            product_id: 1,
            name: 'Muslo de pollo',
            unit: 'kg',
            quantity: '2.000',
            unit_price_usd: '4.0000',
            unit_price_ves: '800.0000',
            tax_rate: '0.00',
            is_tax_exempt: true,
            line_subtotal_ves: '1600.00',
            line_subtotal_usd: '8.00',
        },
        {
            id: 2,
            product_id: 2,
            name: 'Jamón cocido',
            unit: 'kg',
            quantity: '1.000',
            unit_price_usd: '10.0000',
            unit_price_ves: '2000.0000',
            tax_rate: '16.00',
            is_tax_exempt: false,
            line_subtotal_ves: '2000.00',
            line_subtotal_usd: '10.00',
        },
    ],
    payments: [
        {
            id: 1,
            payment_method_id: 5,
            payment_method_name: 'Efectivo USD',
            currency: 'USD',
            amount: '15.00',
            equivalent_ves: '3000.00',
            equivalent_usd: '15.00',
            reference: null,
        },
        {
            id: 2,
            payment_method_id: 1,
            payment_method_name: 'Efectivo Bs',
            currency: 'VES',
            amount: '1000.00',
            equivalent_ves: '1000.00',
            equivalent_usd: '5.00',
            reference: null,
        },
    ],
};

describe('SaleReceipt (BR-22, BR-23, BR-24)', () => {
    it('muestra estructura tipo comprobante fiscal venezolano pero NUNCA dice "factura" ni "SENIAT"', () => {
        const wrapper = mount(SaleReceipt, {
            props: { sale: sampleSale, company },
        });

        const text = wrapper.text();
        expect(text).toContain('Distribuidora Demo, C.A.');
        expect(text).toContain('J-31001116-8');
        expect(text).toContain('Restaurante Demo, C.A.');
        expect(text).toContain('RECIBO DE VENTA');
        expect(text).toContain('El ticket no es comprobante fiscal');
        expect(text).toContain('(E)');
        expect(text).toContain('EXENTO (E)');
        expect(text).toContain('BASE IMPONIBLE G16,00%');
        expect(text).toContain('IVA');
        expect(text).not.toContain('BI IGTF');
        expect(text).not.toContain('IGTF');
        expect(text).toContain('Vuelto entregado (VES)');
        expect(text).not.toMatch(/factura/i);
        expect(text).not.toMatch(/seniat/i);
    });

    it('mapea prefijos de alícuota SNAT (G 16%, R 8%, A 31%) y muestra BI IGTF solo cuando aplica IGTF [BR-20][BR-24]', () => {
        const saleWithRatesAndIgtf: PosSaleDto = {
            ...sampleSale,
            tax_breakdown: [
                { rate: '8.00', base_ves: '1000.00', tax_ves: '80.00', base_usd: '5.00', tax_usd: '0.40' },
                { rate: '16.00', base_ves: '2000.00', tax_ves: '320.00', base_usd: '10.00', tax_usd: '1.60' },
                { rate: '31.00', base_ves: '500.00', tax_ves: '155.00', base_usd: '2.50', tax_usd: '0.78' },
            ],
            igtf_rate: '3.00',
            igtf_base_ves: '3000.00',
            igtf_amount_ves: '90.00',
            igtf_amount_usd: '0.45',
            total_ves: '4010.00',
            total_usd: '20.05',
        };

        const wrapper = mount(SaleReceipt, {
            props: { sale: saleWithRatesAndIgtf, company },
        });

        const text = wrapper.text();
        expect(text).toContain('BASE IMPONIBLE R8,00%');
        expect(text).toContain('BASE IMPONIBLE G16,00%');
        expect(text).toContain('BASE IMPONIBLE A31,00%');
        expect(text).toContain('BI IGTF (Bs):');
        expect(text).toContain('Bs 3.000,00');
        expect(text).toContain('IGTF (3,00%) (Bs):');
        expect(text).toContain('Bs 90,00');
        expect(text).not.toMatch(/factura/i);
        expect(text).not.toMatch(/seniat/i);
    });
});
