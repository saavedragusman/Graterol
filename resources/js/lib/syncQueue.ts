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

export const MAX_SYNC_BATCH_SIZE = 50;
export const SYNC_FETCH_TIMEOUT_MS = 15_000;
export const SYNC_LOCK_NAME = 'erp_pos_offline_sync_v1';

export class SyncHttpError extends Error {
    public readonly status: number;

    constructor(status: number, message: string) {
        super(message);
        this.name = 'SyncHttpError';
        this.status = status;
    }
}

/** Distingue caídas reales de red o timeout de respuestas HTTP 4xx/5xx del servidor. */
export function isNetworkOrTimeoutError(error: unknown): boolean {
    if (error instanceof SyncHttpError) {
        return false;
    }
    if (error instanceof TypeError) {
        return true;
    }
    if (typeof error === 'object' && error !== null && 'name' in error) {
        const name = (error as { name?: unknown }).name;
        if (name === 'TimeoutError' || name === 'AbortError') {
            return true;
        }
    }

    return typeof navigator !== 'undefined' && navigator.onLine === false;
}

function createFetchTimeout(timeoutMs: number): { signal: AbortSignal | undefined; cleanup: () => void } {
    if (typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function') {
        return { signal: AbortSignal.timeout(timeoutMs), cleanup: () => {} };
    }
    if (typeof AbortController !== 'undefined') {
        const controller = new AbortController();
        const timer = setTimeout(() => {
            const err = typeof DOMException !== 'undefined'
                ? new DOMException('La solicitud de sincronización superó el tiempo de espera.', 'TimeoutError')
                : Object.assign(new Error('La solicitud de sincronización superó el tiempo de espera.'), { name: 'TimeoutError' });
            controller.abort(err);
        }, timeoutMs);

        return {
            signal: controller.signal,
            cleanup: () => clearTimeout(timer),
        };
    }

    return { signal: undefined, cleanup: () => {} };
}

async function withSyncLock<T>(task: () => Promise<T>): Promise<T> {
    if (
        typeof navigator !== 'undefined' &&
        'locks' in navigator &&
        navigator.locks &&
        typeof navigator.locks.request === 'function'
    ) {
        return navigator.locks.request(SYNC_LOCK_NAME, { mode: 'exclusive' }, task);
    }

    return task();
}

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
    const { signal, cleanup } = createFetchTimeout(SYNC_FETCH_TIMEOUT_MS);

    try {
        const response = await fetch('/pos/sales/sync', {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': getCsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ sales }),
        });

        if (!response.ok) {
            let message = `Error al sincronizar (${response.status}).`;
            try {
                const errorBody = (await response.json()) as { message?: string };
                if (typeof errorBody.message === 'string' && errorBody.message.trim() !== '') {
                    message = errorBody.message;
                }
            } catch {
                // Respuesta no JSON; conserva mensaje genérico con estado HTTP.
            }
            throw new SyncHttpError(response.status, message);
        }

        const body = (await response.json()) as { results?: SyncItemResult[] };
        return body.results ?? [];
    } finally {
        cleanup();
    }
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

        syncing = true;
        try {
            return await withSyncLock(async () => {
                // Leer la cola DENTRO del bloqueo exclusivo evita duplicar envíos entre pestañas (BR-26).
                const queue = await db.listQueue();
                if (queue.length === 0) {
                    return { synced: 0, duplicates: 0, failed: 0, discrepancies: 0, results: [] };
                }

                const allResults: SyncItemResult[] = [];
                let synced = 0;
                let duplicates = 0;
                let failed = 0;
                let discrepancies = 0;

                for (let offset = 0; offset < queue.length; offset += MAX_SYNC_BATCH_SIZE) {
                    const chunk = queue.slice(offset, offset + MAX_SYNC_BATCH_SIZE);
                    const chunkResults = await sendChunkWithIsolation(chunk, transport);
                    allResults.push(...chunkResults);

                    const byUuid = new Map(chunkResults.map((r) => [r.client_uuid, r]));
                    const updates: OfflineQueueItem[] = [];
                    const removeUuids: string[] = [];

                    for (const item of chunk) {
                        const outcome = byUuid.get(item.client_uuid);
                        if (!outcome) {
                            failed += 1;
                            updates.push({
                                ...item,
                                status: 'error',
                                attempts: item.attempts + 1,
                                last_error: 'Sin respuesta del servidor para esta venta.',
                            });
                            continue;
                        }

                        if (outcome.status === 'synced' || outcome.status === 'duplicate') {
                            removeUuids.push(item.client_uuid);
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
                            updates.push({
                                ...item,
                                status: 'error',
                                attempts: item.attempts + 1,
                                last_error: outcome.error ?? 'Error desconocido al sincronizar.',
                            });
                        }
                    }

                    await db.applyQueueBatch(updates, removeUuids);
                }

                return { synced, duplicates, failed, discrepancies, results: allResults };
            });
        } finally {
            syncing = false;
        }
    }

    async function discardFailedItem(clientUuid: string): Promise<boolean> {
        const items = await db.listQueue();
        const target = items.find((item) => item.client_uuid === clientUuid);
        if (!target || target.status !== 'error') {
            return false;
        }
        await db.removeQueueItem(clientUuid);
        return true;
    }

    return {
        enqueueSale,
        getPending,
        hasInvoiceNumberInQueue,
        syncAll,
        discardFailedItem,
    };
}

async function sendChunkWithIsolation(
    chunk: OfflineQueueItem[],
    transport: SyncTransport,
): Promise<SyncItemResult[]> {
    try {
        return await transport(chunk.map((item) => item.payload));
    } catch (error) {
        if (!(error instanceof SyncHttpError) || error.status !== 422) {
            throw error;
        }

        if (chunk.length === 1) {
            return [
                {
                    client_uuid: chunk[0].client_uuid,
                    status: 'error',
                    error: error.message,
                },
            ];
        }

        // Un solo ítem inválido rechazó el lote completo con 422: aislamos uno por uno
        // para que las ventas válidas sincronicen y solo las rechazadas queden en error.
        const isolated: SyncItemResult[] = [];
        for (const item of chunk) {
            try {
                const res = await transport([item.payload]);
                isolated.push(...res);
            } catch (singleError) {
                if (singleError instanceof SyncHttpError && singleError.status === 422) {
                    isolated.push({
                        client_uuid: item.client_uuid,
                        status: 'error',
                        error: singleError.message,
                    });
                } else {
                    throw singleError;
                }
            }
        }
        return isolated;
    }
}
