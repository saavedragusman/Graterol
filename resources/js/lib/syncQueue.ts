import { offlineDb, createOfflineDb } from './offlineDb';
import type { OfflineQueueItem, PendingOfflineSalePayload, PosSaleDto } from './posTypes';

/**
 * BR-26: gestor de cola y sincronización idempotente de ventas hechas sin conexión.
 */

export interface SyncItemResult {
    client_uuid: string;
    status: 'synced' | 'duplicate' | 'error';
    sale_id?: number;
    sale_code?: string;
    has_sync_discrepancy?: boolean;
    needs_inventory_adjustment?: boolean;
    is_duplicate_invoice?: boolean;
    total_ves?: string;
    total_usd?: string;
    error?: string;
}

export interface SyncBatchSummary {
    synced: number;
    duplicates: number;
    failed: number;
    discrepancies: number;
    results: SyncItemResult[];
}

export type SyncTransport = (sales: PendingOfflineSalePayload[]) => Promise<SyncItemResult[]>;

export function generateClientUuid(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    // Respaldo RFC 4122 v4 determinísticamente válido si randomUUID no existe.
    const bytes = new Uint8Array(16);
    for (let i = 0; i < 16; i += 1) {
        bytes[i] = Math.floor(Math.random() * 256);
    }
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function getCsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    return meta?.content ?? '';
}

export async function defaultSyncTransport(sales: PendingOfflineSalePayload[]): Promise<SyncItemResult[]> {
    const response = await fetch('/pos/sales/sync', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': getCsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({ sales }),
    });

    if (!response.ok) {
        throw new Error(`Error al sincronizar (${response.status}).`);
    }

    const body = (await response.json()) as { results?: SyncItemResult[] };
    return body.results ?? [];
}

export function createSyncManager(
    db: ReturnType<typeof createOfflineDb> = offlineDb,
    transport: SyncTransport = defaultSyncTransport,
) {
    let syncing = false;

    async function enqueueSale(
        payload: PendingOfflineSalePayload,
        receiptPreview: PosSaleDto,
    ): Promise<OfflineQueueItem> {
        const item: OfflineQueueItem = {
            client_uuid: payload.client_uuid,
            type: 'sale',
            status: 'pending',
            attempts: 0,
            last_error: null,
            created_at: payload.sold_at,
            payload,
            receipt_preview: receiptPreview,
        };

        await db.enqueueItem(item);
        return item;
    }

    async function getPending(): Promise<OfflineQueueItem[]> {
        return db.listQueue();
    }

    async function hasInvoiceNumberInQueue(invoiceNumber: string): Promise<boolean> {
        const clean = invoiceNumber.trim();
        if (!clean) {
            return false;
        }
        const items = await db.listQueue();
        return items.some((item) => (item.payload.invoice_number ?? '').trim() === clean);
    }

    async function syncAll(): Promise<SyncBatchSummary> {
        if (syncing) {
            return { synced: 0, duplicates: 0, failed: 0, discrepancies: 0, results: [] };
        }

        const queue = await db.listQueue();
        if (queue.length === 0) {
            return { synced: 0, duplicates: 0, failed: 0, discrepancies: 0, results: [] };
        }

        syncing = true;
        try {
            const results = await transport(queue.map((item) => item.payload));
            const byUuid = new Map(results.map((r) => [r.client_uuid, r]));

            let synced = 0;
            let duplicates = 0;
            let failed = 0;
            let discrepancies = 0;

            for (const item of queue) {
                const outcome = byUuid.get(item.client_uuid);
                if (!outcome) {
                    failed += 1;
                    await db.updateQueueItem({
                        ...item,
                        status: 'error',
                        attempts: item.attempts + 1,
                        last_error: 'Sin respuesta del servidor para esta venta.',
                    });
                    continue;
                }

                if (outcome.status === 'synced' || outcome.status === 'duplicate') {
                    await db.removeQueueItem(item.client_uuid);
                    if (outcome.status === 'synced') {
                        synced += 1;
                    } else {
                        duplicates += 1;
                    }
                    if (outcome.has_sync_discrepancy) {
                        discrepancies += 1;
                    }
                } else {
                    failed += 1;
                    await db.updateQueueItem({
                        ...item,
                        status: 'error',
                        attempts: item.attempts + 1,
                        last_error: outcome.error ?? 'Error desconocido al sincronizar.',
                    });
                }
            }

            return { synced, duplicates, failed, discrepancies, results };
        } finally {
            syncing = false;
        }
    }

    return {
        enqueueSale,
        getPending,
        hasInvoiceNumberInQueue,
        syncAll,
    };
}
