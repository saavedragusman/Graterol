export type CurrencyCode = 'VES' | 'USD';
export type PriceListCode = 'detail' | 'wholesale';
export type ProductUnit = 'kg' | 'piece';
export type CustomerTypeCode = 'final_consumer' | 'taxpayer';
export type PaymentConditionCode = 'cash' | 'credit';

export interface PosCompanyInfo {
    name: string;
    rif: string | null;
    fiscal_address: string | null;
    logo_url: string | null;
}

export interface PosSettings {
    igtf_enabled: boolean;
    igtf_rate: string;
    scale_ean13_prefix: string;
    require_manual_invoice: boolean;
    allow_sale_without_stock: boolean;
    default_currency: CurrencyCode;
}

export interface PosExchangeRate {
    rate: string;
    effective_at: string;
    date: string;
}

export interface PosProductPrice {
    amount: string;
    currency: CurrencyCode;
}

export interface PosProduct {
    id: number;
    name: string;
    plu_code: string | null;
    image_url?: string | null;
    unit: ProductUnit;
    category: 'natural_meat' | 'charcuteria' | 'other';
    tax_rate: string;
    is_tax_exempt: boolean;
    stock: string;
    prices: {
        detail: PosProductPrice | null;
        wholesale: PosProductPrice | null;
    };
}

export interface PosPaymentMethod {
    id: number;
    code: string;
    name: string;
    currency: CurrencyCode;
    is_cash: boolean;
    requires_reference: boolean;
    applies_igtf: boolean;
    icon: string | null;
}

export interface PosCustomer {
    id: number;
    type: CustomerTypeCode;
    document_id: string;
    name: string;
    phone: string | null;
    address: string | null;
    credit_authorized?: boolean;
    credit_limit_usd?: string | null;
    credit_term_days?: number;
    credit_balance_usd?: string;
    overdue_amount_usd?: string;
    overdue_count?: number;
}

export interface PosCustomerReceivables {
    customer_id: number;
    credit_authorized: boolean;
    credit_limit_usd: string | null;
    credit_term_days: number;
    credit_balance_usd: string;
    credit_available_usd: string | null;
    overdue_amount_usd: string;
    overdue_count: number;
}

export interface PosPermissions {
    can_sell_credit: boolean;
    can_override_credit: boolean;
    can_manage_rates?: boolean;
}

export interface PosExpectedRow {
    payment_method_id: number;
    code: string;
    name: string;
    currency: CurrencyCode;
    is_cash: boolean;
    opening_amount: string;
    payments_in: string;
    change_out: string;
    expected_amount: string;
}

export interface PosCashSession {
    id: number;
    status: 'open' | 'closed';
    opened_at: string;
    expected: PosExpectedRow[];
}

export interface PosSaleLineDto {
    id?: number;
    product_id: number;
    name: string;
    unit: ProductUnit;
    quantity: string;
    unit_price_usd: string;
    unit_price_ves: string;
    tax_rate: string;
    is_tax_exempt: boolean;
    line_subtotal_ves: string;
    line_subtotal_usd: string;
}

export interface PosSalePaymentDto {
    id?: number;
    payment_method_id: number;
    payment_method_name: string;
    currency: CurrencyCode;
    amount: string;
    equivalent_ves: string;
    equivalent_usd: string;
    reference: string | null;
}

export interface PosFiscalDocumentDto {
    id?: number;
    invoice_number: string;
    control_number: string;
    is_duplicate_number: boolean;
    is_contingency: boolean;
    status: string;
}

export interface PosSaleDto {
    id?: number;
    code: string;
    client_uuid: string;
    status: 'confirmed' | 'voided' | 'pending_offline';
    price_list: PriceListCode;
    payment_condition: PaymentConditionCode;
    credit_amount_usd?: string;
    credit_due_at?: string | null;
    exchange_rate: string;
    exchange_rate_date: string | null;
    exempt_subtotal_ves: string;
    exempt_subtotal_usd: string;
    taxable_subtotal_ves: string;
    taxable_subtotal_usd: string;
    tax_total_ves: string;
    tax_total_usd: string;
    tax_breakdown: Array<{
        rate: string;
        base_ves: string;
        tax_ves: string;
        base_usd: string;
        tax_usd: string;
    }>;
    igtf_rate: string;
    igtf_base_ves: string;
    igtf_amount_ves: string;
    igtf_amount_usd: string;
    total_ves: string;
    total_usd: string;
    paid_total_ves: string;
    change_amount: string;
    change_currency: CurrencyCode | null;
    change_equivalent_ves: string;
    change_equivalent_usd: string;
    created_offline: boolean;
    has_sync_discrepancy: boolean;
    sync_discrepancy_details?: Record<string, unknown> | null;
    needs_inventory_adjustment: boolean;
    sold_at: string;
    cashier_name: string;
    customer: {
        id?: number;
        type: CustomerTypeCode;
        document_id: string;
        name: string;
        address: string | null;
    } | null;
    fiscal_document: PosFiscalDocumentDto | null;
    lines: PosSaleLineDto[];
    payments: PosSalePaymentDto[];
}

export interface PosBootstrapSnapshot {
    snapshot_at: string;
    company: PosCompanyInfo;
    settings: PosSettings;
    exchange_rate: PosExchangeRate | null;
    products: PosProduct[];
    payment_methods: PosPaymentMethod[];
    customers: PosCustomer[];
    permissions?: PosPermissions;
    cash_session: PosCashSession | null;
    session_sales: PosSaleDto[];
    used_invoice_numbers: string[];
    used_control_numbers?: string[];
}

export interface CreditOverridePayload {
    approved: boolean;
    email?: string | null;
    password?: string | null;
    reason?: string | null;
}

export interface PendingOfflineSalePayload {
    client_uuid: string;
    cash_session_id: number | null;
    customer_id: number | null;
    customer?: {
        type: CustomerTypeCode;
        document_id: string;
        name: string;
        phone?: string | null;
        address?: string | null;
    } | null;
    price_list: PriceListCode;
    payment_condition?: PaymentConditionCode;
    credit_override?: CreditOverridePayload | null;
    lines: Array<{
        product_id: number;
        quantity: string;
        scale_barcode?: string | null;
    }>;
    payments: Array<{
        payment_method_id: number;
        amount: string;
        reference?: string | null;
    }>;
    change_currency: CurrencyCode;
    change_payment_method_id: number | null;
    invoice_number?: string | null;
    control_number?: string | null;
    sold_at: string;
    provisional: {
        exchange_rate: string;
        total_ves: string;
        total_usd: string;
    };
}

/**
 * Entrada de cola offline extensible (M5: 'sale'; costura lista para M5b: 'customer_payment').
 */
export interface OfflineQueueItem {
    client_uuid: string;
    type: 'sale';
    status: 'pending' | 'syncing' | 'error';
    attempts: number;
    last_error: string | null;
    created_at: string;
    payload: PendingOfflineSalePayload;
    receipt_preview: PosSaleDto;
}
