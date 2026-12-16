import { toRaw } from 'vue';
import type { OfflineQueueItem, PosBootstrapSnapshot } from './posTypes';

/**
 * BR-26 (DEC-11 A): almacenamiento local sin dependencias sobre IndexedDB nativo,
 * con respaldo transparente en memoria para pruebas unitarias (jsdom) o entornos sin IDB.
 */

const DB_NAME = 'erp_pos_offline_v1';
const DB_VERSION = 1;
const STORE_SNAPSHOT = 'snapshot';
const STORE_QUEUE = 'pending_queue';
const SNAPSHOT_KEY = 'current';

/** Desenvuelve recursivamente proxies reactivos de Vue antes de structuredClone (evita DataCloneError). */
function deepToRaw<T>(value: T): T {
    const raw = toRaw(value);

    if (raw === null || typeof raw !== 'object') {
        return raw;
    }

    if (Array.isArray(raw)) {
        return raw.map((entry) => deepToRaw(entry)) as unknown as T;
    }

    if (raw instanceof Date || raw instanceof RegExp) {
        return raw;
    }

    const plain: Record<string, unknown> = {};
    for (const [key, entry] of Object.entries(raw as Record<string, unknown>)) {
        plain[key] = deepToRaw(entry);
    }

    return plain as T;
}

/** Convierte proxies reactivos de Vue a objetos planos clonables mediante structuredClone(toRaw(...)). */
export function clonePlain<T>(value: T): T {
    const unwrapped = deepToRaw(value);
    if (typeof structuredClone === 'function') {
        return structuredClone(unwrapped);
    }

    return JSON.parse(JSON.stringify(unwrapped)) as T;
}

export interface OfflineStorageDriver {
    saveSnapshot(snapshot: PosBootstrapSnapshot): Promise<void>;
    loadSnapshot(): Promise<PosBootstrapSnapshot | null>;
    enqueueItem(item: OfflineQueueItem): Promise<void>;
    listQueue(): Promise<OfflineQueueItem[]>;
    updateQueueItem(item: OfflineQueueItem): Promise<void>;
    removeQueueItem(clientUuid: string): Promise<void>;
    applyQueueBatch(updates: OfflineQueueItem[], removeUuids: string[]): Promise<void>;
    clearAll(): Promise<void>;
}

class MemoryOfflineDriver implements OfflineStorageDriver {
    private snapshot: PosBootstrapSnapshot | null = null;
    private queue = new Map<string, OfflineQueueItem>();

    async saveSnapshot(snapshot: PosBootstrapSnapshot): Promise<void> {
        this.snapshot = clonePlain(snapshot);
    }

    async loadSnapshot(): Promise<PosBootstrapSnapshot | null> {
        return this.snapshot ? clonePlain(this.snapshot) : null;
    }

    async enqueueItem(item: OfflineQueueItem): Promise<void> {
        this.queue.set(item.client_uuid, clonePlain(item));
    }

    async listQueue(): Promise<OfflineQueueItem[]> {
        return Array.from(this.queue.values())
            .sort((a, b) => a.created_at.localeCompare(b.created_at))
            .map((item) => clonePlain(item));
    }

    async updateQueueItem(item: OfflineQueueItem): Promise<void> {
        this.queue.set(item.client_uuid, clonePlain(item));
    }

    async removeQueueItem(clientUuid: string): Promise<void> {
        this.queue.delete(clientUuid);
    }

    async applyQueueBatch(updates: OfflineQueueItem[], removeUuids: string[]): Promise<void> {
        for (const uuid of removeUuids) {
            this.queue.delete(uuid);
        }
        for (const item of updates) {
            this.queue.set(item.client_uuid, clonePlain(item));
        }
    }

    async clearAll(): Promise<void> {
        this.snapshot = null;
        this.queue.clear();
    }
}

class IndexedDbOfflineDriver implements OfflineStorageDriver {
    private dbPromise: Promise<IDBDatabase> | null = null;

    private open(): Promise<IDBDatabase> {
        if (this.dbPromise) {
            return this.dbPromise;
        }

        this.dbPromise = new Promise<IDBDatabase>((resolve, reject) => {
            const request = indexedDB.open(DB_NAME, DB_VERSION);

            request.onupgradeneeded = () => {
                const db = request.result;
                if (!db.objectStoreNames.contains(STORE_SNAPSHOT)) {
                    db.createObjectStore(STORE_SNAPSHOT);
                }
                if (!db.objectStoreNames.contains(STORE_QUEUE)) {
                    db.createObjectStore(STORE_QUEUE, { keyPath: 'client_uuid' });
                }
            };

            request.onsuccess = () => {
                const db = request.result;
                db.onversionchange = () => {
                    db.close();
                    this.dbPromise = null;
                };
                db.onclose = () => {
                    this.dbPromise = null;
                };
                resolve(db);
            };
            request.onerror = () => {
                this.dbPromise = null;
                reject(request.error ?? new Error('No se pudo abrir IndexedDB.'));
            };
            request.onblocked = () => {
                this.dbPromise = null;
                reject(new Error('La base local IndexedDB está bloqueada por otra pestaña.'));
            };
        });

        return this.dbPromise;
    }

    async saveSnapshot(snapshot: PosBootstrapSnapshot): Promise<void> {
        const db = await this.open();
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction(STORE_SNAPSHOT, 'readwrite');
            tx.objectStore(STORE_SNAPSHOT).put(clonePlain(snapshot), SNAPSHOT_KEY);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error ?? new Error('Error guardando snapshot local.'));
        });
    }

    async loadSnapshot(): Promise<PosBootstrapSnapshot | null> {
        const db = await this.open();
        return new Promise<PosBootstrapSnapshot | null>((resolve, reject) => {
            const tx = db.transaction(STORE_SNAPSHOT, 'readonly');
            const req = tx.objectStore(STORE_SNAPSHOT).get(SNAPSHOT_KEY);
            req.onsuccess = () => resolve((req.result as PosBootstrapSnapshot | undefined) ?? null);
            req.onerror = () => reject(req.error ?? new Error('Error leyendo snapshot local.'));
        });
    }

    async enqueueItem(item: OfflineQueueItem): Promise<void> {
        const db = await this.open();
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction(STORE_QUEUE, 'readwrite');
            tx.objectStore(STORE_QUEUE).put(clonePlain(item));
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error ?? new Error('Error encolando venta sin conexión.'));
        });
    }

    async listQueue(): Promise<OfflineQueueItem[]> {
        const db = await this.open();
        return new Promise<OfflineQueueItem[]>((resolve, reject) => {
            const tx = db.transaction(STORE_QUEUE, 'readonly');
            const req = tx.objectStore(STORE_QUEUE).getAll();
            req.onsuccess = () => {
                const items = (req.result as OfflineQueueItem[] | undefined) ?? [];
                items.sort((a, b) => a.created_at.localeCompare(b.created_at));
                resolve(items);
            };
            req.onerror = () => reject(req.error ?? new Error('Error listando cola offline.'));
        });
    }

    async updateQueueItem(item: OfflineQueueItem): Promise<void> {
        await this.enqueueItem(item);
    }

    async removeQueueItem(clientUuid: string): Promise<void> {
        const db = await this.open();
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction(STORE_QUEUE, 'readwrite');
            tx.objectStore(STORE_QUEUE).delete(clientUuid);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error ?? new Error('Error eliminando venta sincronizada.'));
        });
    }

    async applyQueueBatch(updates: OfflineQueueItem[], removeUuids: string[]): Promise<void> {
        if (updates.length === 0 && removeUuids.length === 0) {
            return;
        }

        const db = await this.open();
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction(STORE_QUEUE, 'readwrite');
            const store = tx.objectStore(STORE_QUEUE);

            for (const uuid of removeUuids) {
                store.delete(uuid);
            }
            for (const item of updates) {
                store.put(clonePlain(item));
            }

            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error ?? new Error('Error actualizando lote de cola offline.'));
            tx.onabort = () => reject(tx.error ?? new Error('Transacción de cola offline abortada.'));
        });
    }

    async clearAll(): Promise<void> {
        const db = await this.open();
        await new Promise<void>((resolve, reject) => {
            const tx = db.transaction([STORE_SNAPSHOT, STORE_QUEUE], 'readwrite');
            tx.objectStore(STORE_SNAPSHOT).clear();
            tx.objectStore(STORE_QUEUE).clear();
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error ?? new Error('Error limpiando almacenamiento local.'));
        });
    }
}

export function createOfflineDb(forceMemory = false): OfflineStorageDriver {
    if (!forceMemory && typeof indexedDB !== 'undefined') {
        return new IndexedDbOfflineDriver();
    }

    return new MemoryOfflineDriver();
}

export const offlineDb = createOfflineDb();
