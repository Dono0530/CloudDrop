// ═══════════════════════════════════════════════════════════════
// UPLOAD ENGINE PRO - Chunked Upload binaire pur (pas FormData)
// Les métadonnées passent dans les headers HTTP → zéro surcharge
// ═══════════════════════════════════════════════════════════════

function readJsonConfig(id, fallback = {}) {
    const element = document.getElementById(id);
    if (!element) return fallback;
    try { return JSON.parse(element.textContent || ''); } catch { return fallback; }
}
const uploadConfig = readJsonConfig('uploadConfig');
const CHUNK_SIZE = Number(uploadConfig.chunk_size) || 8 * 1024 * 1024;
const MAX_FILE = Number(uploadConfig.max_file_size) || 100 * 1024 * 1024 * 1024;
const CONCURRENT = Math.max(1, Number(uploadConfig.concurrent_limit) || 2);
const CHUNK_CONCURRENCY = Math.max(1, Number(uploadConfig.chunk_concurrency) || 2);
const FILE_ICON_CLASSES = readJsonConfig('fileIconConfig');
const MAX_RETRIES = 5;
const ENDPOINT = '/php/upload_chunk.php';
const RESUME_ENDPOINT = '/php/upload_resume.php';
const PROGRESS_ENDPOINT = '/php/upload_progress.php';
const CANCEL_ENDPOINT = '/php/upload_cancel.php';
const RESUME_STORAGE_KEY = 'clouddrop-upload-resume-v1';
const RESUME_TTL_MS = Math.max(60, Number(uploadConfig.resume_ttl_seconds) || 600) * 1000;
const RESUME_OWNER_ID = Math.max(0, Number(uploadConfig.user_id) || 0);
const FINALIZE_IDLE_TIMEOUT_MS = 5 * 60 * 1000;

// Conserver uniquement la référence autorisée par le navigateur, jamais les octets.
const sourceHandles = new WeakMap();
let handleDatabase;
async function withHandles(operation) {
    try {
        if (!globalThis.indexedDB || !RESUME_OWNER_ID) return null;
        handleDatabase ??= new Promise((resolve, reject) => {
            const request = indexedDB.open('clouddrop-upload-sources', 1);
            request.onupgradeneeded = () => request.result.createObjectStore('sources');
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
            request.onblocked = () => reject(new Error('Stockage indisponible'));
        });
        const db = await handleDatabase;
        return await new Promise((resolve, reject) => {
            const tx = db.transaction('sources', 'readwrite');
            const request = operation(tx.objectStore('sources'));
            tx.oncomplete = () => resolve(request?.result);
            tx.onabort = () => reject(tx.error);
        });
    } catch { return null; }
}

function handleKey(id) {
    return RESUME_OWNER_ID + ':' + id;
}

function pruneHandles() {
    void withHandles(store => {
        const cursor = store.openCursor();
        cursor.onsuccess = () => {
            const row = cursor.result;
            if (!row) return;
            if (row.value.expires <= Date.now()) row.delete();
            row.continue();
        };
    });
}

async function restoreSource(transfer) {
    const saved = await withHandles(store => store.get(handleKey(transfer.id)));
    if (!saved || saved.expires <= Date.now() || transfer.deadline <= Date.now()) return null;
    try {
        const handle = saved.handle;
        if (await handle.queryPermission({mode:'read'}) !== 'granted'
            && await handle.requestPermission({mode:'read'}) !== 'granted') return null;
        const file = await handle.getFile();
        if (file.lastModified !== saved.modified || file.size !== transfer.size
            || file.name.normalize('NFC') !== transfer.name) return null;
        sourceHandles.set(file, handle);
        return file;
    } catch { return null; }
}

function resumeStorageKey() {
    return `${RESUME_STORAGE_KEY}:${RESUME_OWNER_ID}`;
}

function validResumeTransfer(value) {
    return value && typeof value === 'object'
        && /^[a-f0-9]{32,64}$/.test(String(value.id || ''))
        && typeof value.name === 'string' && value.name.length > 0
        && Number.isInteger(value.size) && value.size > 0
        && Number.isInteger(value.lastModified) && value.lastModified >= 0
        && Number.isInteger(value.totalChunks) && value.totalChunks > 0
        && Number.isInteger(value.folderId) && value.folderId >= 0
        && Number.isFinite(value.updatedAt);
}

function readResumeTransfers() {
    try {
        const parsed = JSON.parse(localStorage.getItem(resumeStorageKey()) || '[]');
        const now = Date.now();
        const transfers = Array.isArray(parsed)
            ? parsed.filter(validResumeTransfer).filter(transfer => transfer.updatedAt + RESUME_TTL_MS > now)
            : [];
        localStorage.setItem(resumeStorageKey(), JSON.stringify(transfers));
        return transfers;
    } catch {
        return [];
    }
}

function writeResumeTransfers(transfers) {
    try { localStorage.setItem(resumeStorageKey(), JSON.stringify(transfers)); } catch {}
}

function findResumeTransfer(file) {
    return readResumeTransfers().find(transfer => transfer.name === file.name
        && transfer.size === file.size && transfer.lastModified === file.lastModified) || null;
}

function persistResumeTransfer(item) {
    const handle = sourceHandles.get(item.file);
    if (handle) {
        const saved = { handle, modified: item.file.lastModified, expires: Date.now() + RESUME_TTL_MS };
        void withHandles(store => store.put(saved, handleKey(item.id)));
    }
    const transfers = readResumeTransfers().filter(transfer => transfer.id !== item.id);
    transfers.push({
        id: item.id,
        name: item.file.name,
        size: item.file.size,
        lastModified: item.file.lastModified,
        totalChunks: item.totalChunks,
        folderId: item.folderId,
        updatedAt: Date.now(),
    });
    writeResumeTransfers(transfers);
}

function forgetResumeTransfer(id) {
    void withHandles(store => store.delete(handleKey(id)));
    writeResumeTransfers(readResumeTransfers().filter(transfer => transfer.id !== id));
}

function fmtBytes(b) {
    if (b === 0) return '0 o';
    const units = ['o','Ko','Mo','Go','To'];
    const power = Math.min(Math.floor(Math.log(b) / Math.log(1024)), units.length - 1);
    const value = Math.round((b / Math.pow(1024, power)) * 100) / 100;
    return value + ' ' + units[power];
}

function fmtSpeed(bps) {
    if (!bps) return '—';
    if (bps < 1024)    return bps.toFixed(0) + ' o/s';
    if (bps < 1048576) return (bps / 1024).toFixed(1) + ' Ko/s';
    return (bps / 1048576).toFixed(1) + ' Mo/s';
}

function fmtETA(sec) {
    if (!isFinite(sec) || sec <= 0) return '';
    if (sec < 60)  return Math.ceil(sec) + 's';
    if (sec < 3600) return Math.floor(sec / 60) + ' min ' + Math.ceil(sec % 60) + 's';
    return Math.floor(sec / 3600) + 'h ' + Math.floor((sec % 3600) / 60) + 'min';
}

function uploadPhaseLabel(phase) {
    return ({
        queued: 'Morceaux reçus · Démarrage de la finalisation',
        assembling: 'Assemblage, empreinte et chiffrement',
        encrypting: 'Publication du fichier chiffré',
        retry_wait: 'Nouvelle tentative automatique en attente',
    })[phase] || 'Finalisation du fichier';
}

function fileExt(name) {
    return name.split('.').pop().toLowerCase();
}

function fileIcon(ext) {
    return FILE_ICON_CLASSES[ext] || 'bi bi-file-earmark-fill';
}

function escapeHtml(t) { const d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

// ── UploadItem ────────────────────────────────────────────────
// All files in the queue share a FIFO budget. Server-side slots cover other tabs.
class ChunkBudget {
    constructor(max) {
        this.max = max;
        this.waiting = [];
        this.active = 0;
        this.reset();
    }
    reset() {
        this.limit = Math.min(2, this.max);
        this.slow = 0;
        this.declines = 0;
        this.samples = 0;
        this.baseline = 0;
        this.rate = 0;
        this.bytes = 0;
    }
    acquire() {
        return new Promise(resolve => {
            this.waiting.push(resolve);
            this.drain();
        });
    }
    drain() {
        while (this.active < this.limit && this.waiting.length) {
            if (!this.active && !this.samples) this.since = performance.now();
            this.active++;
            this.waiting.shift()();
        }
    }
    release(ok, elapsed, bytes) {
        this.active--;
        if (ok && !this.baseline) this.baseline = elapsed;
        this.slow = ok && elapsed > 2 * this.baseline ? this.slow + 1 : 0;
        this.bytes += bytes;
        if (!ok || this.slow >= 3) {
            this.limit = Math.max(1, Math.floor(this.limit / 2));
            this.slow = this.declines = 0;
            this.samples = 0;
            this.bytes = this.rate = 0;
            this.since = performance.now();
        } else if (++this.samples >= 6) {
            const now = performance.now();
            const rate = this.bytes / Math.max(1, now - this.since);
            this.declines = this.rate && rate < .8 * this.rate ? this.declines + 1 : 0;
            if (this.declines >= 2 && this.limit > 2) {
                this.limit--;
                this.declines = 0;
            } else if (this.waiting.length && (this.limit < 2 || rate > this.rate * 1.05)) {
                this.limit = Math.min(this.limit + 1, this.max);
            }
            this.rate = this.rate ? .75 * this.rate + .25 * rate : rate;
            this.since = now;
            this.bytes = 0;
            this.samples = 0;
        }
        if (ok) this.baseline = .85 * this.baseline + .15 * elapsed;
        this.drain();
    }
}
const chunkBudget = uploadConfig.adaptive
    ? new ChunkBudget(Math.min(4, CONCURRENT * CHUNK_CONCURRENCY)) : null;

function unpackChunks(encoded, count) {
    const raw = atob(encoded);
    if (raw.length % 36 || raw.length > count * 36) throw new Error('Reprise invalide');
    const bytes = Uint8Array.from(raw, c => c.charCodeAt(0));
    const view = new DataView(bytes.buffer);
    const chunks = [];
    for (let offset = 0; offset < bytes.length; offset += 36) {
        const index = view.getUint32(offset);
        if (index >= count || index <= (chunks.at(-1)?.index ?? -1)) throw new Error('Index invalide');
        const sha256 = Array.from(bytes.subarray(offset + 4, offset + 36), b => b.toString(16).padStart(2, '0')).join('');
        chunks.push({ index, sha256 });
    }
    return chunks;
}

class UploadItem {
    constructor(file, index, folderId, resumeSession = null) {
        this.file = file;
        this.index = index;
        this.resumeSession = resumeSession;
        this.keepResumeDestination = resumeSession !== null;
        this.folderId = resumeSession ? resumeSession.folderId : (folderId || 0);
        this.id = resumeSession?.id || Array.from(crypto.getRandomValues(new Uint8Array(32)), byte => byte.toString(16).padStart(2, '0')).join('');
        this.totalChunks = Math.ceil(file.size / CHUNK_SIZE);
        this.uploaded = 0;
        this.status = 'pending';
        this.phase = 'receiving';
        this.error = null;
        this.speed = 0;
        this.eta = 0;
        this.progress = 0;
        this.abortRequests = new Set();
        this.confirmedChunks = new Set();
        this.activeChunkBytes = new Map();
        this.samples = [];
    }

    async upload(onProgress) {
        this.status = 'uploading';
        this.error = null;
        this.confirmedChunks = new Set();
        this.activeChunkBytes.clear();
        this.confirmedBytes = 0;
        this.speed = this.eta = 0;
        this.samples = [];
        this.sentBytes = 0;
        this.sentByIndex = new Map();
        this.pendingHashes = new Map();
        this._persist();
        onProgress(this);

        const resumed = await this._loadResumeState();
        if (this.status === 'cancelled') return;
        if (resumed.complete) {
            this.uploaded = this.file.size;
            this.progress = 100;
            this.status = 'done';
            forgetResumeTransfer(this.id);
            onProgress(this);
            return;
        }
        if (resumed.notFound && this.resumeSession?.deadline) {
            forgetResumeTransfer(this.id);
            this.status = 'error';
            this.error = 'Cet envoi a expiré ou a été supprimé. Ajoutez le fichier à nouveau.';
            onProgress(this);
            return;
        }
        if (!resumed.ok && !resumed.notFound) {
            if (resumed.clear) forgetResumeTransfer(this.id);
            this.status = 'error';
            this.error = resumed.error;
            onProgress(this);
            return;
        }
        if (resumed.ok && ['failed', 'cancelled'].includes(resumed.state)) {
            this.status = resumed.state === 'cancelled' ? 'cancelled' : 'error';
            this.error = resumed.error || (resumed.state === 'failed'
                ? 'La finalisation a échoué. Les morceaux sont conservés pendant 10 minutes. Relancez l’envoi depuis cette liste.'
                : 'Le transfert a été annulé.');
            if (resumed.state === 'cancelled') {
                forgetResumeTransfer(this.id);
                await this._cleanupRemote();
            }
            onProgress(this);
            return;
        }
        if (resumed.ok && ['queued', 'assembling', 'encrypting', 'retry_wait'].includes(resumed.state)) {
            this.uploaded = this.file.size;
            this.progress = 90;
            this.status = 'finalizing';
            this.phase = resumed.phase || resumed.state;
            onProgress(this);
            await this._waitForFinalization(onProgress);
            return;
        }

        if (resumed.ok) {
            for (const chunk of resumed.received) {
                const start = chunk.index * CHUNK_SIZE;
                let localHash;
                try {
                    localHash = await this._digest(this.file.slice(start, Math.min(start + CHUNK_SIZE, this.file.size)));
                } catch {
                    if (this.status === 'cancelled') return;
                    this.status = 'error';
                    this.error = 'Impossible de relire ce fichier. Sélectionnez-le à nouveau pour reprendre.';
                    onProgress(this);
                    return;
                }
                if (this.status !== 'uploading') return;
                if (localHash === chunk.sha256) {
                    this.confirmedChunks.add(chunk.index);
                    this.confirmedBytes += Math.min(CHUNK_SIZE, this.file.size - start);
                } else {
                    this.status = 'error';
                    this.error = 'Fichier modifié. Retirez-le de la liste puis ajoutez-le pour démarrer un nouvel envoi.';
                    onProgress(this);
                    return;
                }
            }
        }
        this._updateProgress(onProgress);
        const pending = [];
        for (let index = 0; index < this.totalChunks; index++) {
            if (!this.confirmedChunks.has(index)) pending.push(index);
        }
        let nextIndex = 0;
        this.samples.push({ time: performance.now(), bytes: 0 });
        let firstError = null;
        const sendWorker = async () => {
            while (this.status === 'uploading' && nextIndex < pending.length) {
                const index = pending[nextIndex++];
                let attempt = 0;
                while (this.status === 'uploading') {
                    if (chunkBudget) await chunkBudget.acquire();
                    const started = performance.now();
                    let result;
                    try {
                        if (this.status !== 'uploading') return;
                        result = await this._sendChunk(index, onProgress, () => pending[nextIndex]);
                    } finally {
                        chunkBudget?.release(result?.ok, performance.now() - started,
                            Math.min(CHUNK_SIZE, this.file.size - index * CHUNK_SIZE));
                    }
                    if (this.status === 'cancelled') return;
                    if (result.ok) {
                        this._recordSent(index, Math.min(CHUNK_SIZE, this.file.size - index * CHUNK_SIZE));
                        this.sentByIndex.delete(index);
                        this.pendingHashes.delete(index);
                        this.confirmedBytes += Math.min(CHUNK_SIZE, this.file.size - index * CHUNK_SIZE);
                        this.confirmedChunks.add(index);
                        this.activeChunkBytes.delete(index);
                        this._updateProgress();
                        this._persist();
                        break;
                    }
                    this.activeChunkBytes.delete(index);
                    this._updateProgress();
                    if (this.status === 'cancelled') return;
                    if (result.fatal || attempt >= MAX_RETRIES) {
                        firstError = result.error || 'Le serveur a refusé un morceau.';
                        this.status = 'error';
                        this.error = firstError;
                        return;
                    }
                    const delay = Math.min(2147483647, Math.max(result.retryMs || 0, Math.min(12000, 500 * (2 ** attempt))) + Math.floor(Math.random() * 350));
                    attempt++;
                    await new Promise(resolve => setTimeout(resolve, delay));
                }
            }
        };
        await Promise.all(Array.from({ length: Math.min(CHUNK_CONCURRENCY, pending.length) }, () => sendWorker()));
        if (this.status !== 'uploading') {
            onProgress(this);
            return;
        }
        if (this.confirmedChunks.size !== this.totalChunks) {
            this.status = 'error';
            this.error = firstError || 'Certains morceaux n’ont pas été confirmés.';
            onProgress(this);
            return;
        }
        this.uploaded = this.file.size;
        this.progress = 90;
        this.status = 'finalizing';
        this.phase = 'queued';
        this.error = null;
        this._persist();
        onProgress(this);
        await this._waitForFinalization(onProgress);
    }

    _persist() {
        persistResumeTransfer(this);
    }

    async _digest(blob) {
        const bytes = await blob.arrayBuffer();
        const digest = await crypto.subtle.digest('SHA-256', bytes);
        return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
    }

    _updateProgress(onProgress) {
        const confirmedBytes = this.confirmedBytes;
        const sendingBytes = Array.from(this.activeChunkBytes.values()).reduce((total, bytes) => total + bytes, 0);
        this.uploaded = Math.min(this.file.size, confirmedBytes + sendingBytes);
        this.progress = this.file.size > 0 ? (this.uploaded / this.file.size) * 90 : 0;
        if (onProgress) onProgress(this);
    }

    _recordSent(index, loaded) {
        // A retry starts at zero. Only count new bytes for this index.
        const previous = this.sentByIndex.get(index) || 0;
        if (loaded <= previous) return;
        this.sentByIndex.set(index, loaded);
        this.sentBytes += loaded - previous;
    }

    sampleSpeed(now) {
        if (!this.samples.length || this.status !== 'uploading') return;
        const samples = this.samples;
        if (now - samples[samples.length - 1].time < 200) return;
        samples.push({ time: now, bytes: this.sentBytes });
        while (samples.length > 1 && samples[1].time <= now - 6000) samples.shift();
        const elapsed = now - samples[0].time;
        if (elapsed < 1000) return;
        this.speed = (this.sentBytes - samples[0].bytes) * 1000 / elapsed;
        this.eta = this.speed > 0 ? (this.file.size - this.uploaded) / this.speed : 0;
    }

    async _loadResumeState() {
        try {
            const response = await fetch(RESUME_ENDPOINT, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {
                    'Content-Type': 'application/json', 'Accept': 'application/json',
                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({
                    file_id: this.id, name: this.file.name, file_size: this.file.size,
                    protocol: chunkBudget ? 2 : 1,
                    total_chunks: this.totalChunks, folder_id: this.folderId,
                }),
            });
            let data = null;
            try { data = await response.json(); } catch {}
            if (!response.ok || !data?.success) {
                const notFound = response.status === 404;
                const clear = [409, 410].includes(response.status) || Boolean(data?.expired);
                return { ok: false, notFound, clear, error: data?.error || `Reprise impossible (${response.status})` };
            }
            if (data.complete) return { ok: true, complete: true, state: 'complete', received: [] };
            if (typeof data.packed_chunks === 'string') {
                return { ...data, ok: true, received: unpackChunks(data.packed_chunks, this.totalChunks) };
            }
            if (!Array.isArray(data.received_chunks)) return { ok: false, error: 'Réponse de reprise invalide' };
            const received = data.received_chunks.filter(chunk => chunk && Number.isInteger(chunk.index)
                && chunk.index >= 0 && chunk.index < this.totalChunks && /^[a-f0-9]{64}$/.test(String(chunk.sha256)));
            return { ok: true, complete: false, state: data.state || 'receiving', phase: data.phase || data.state || 'receiving', error: data.error || '', received };
        } catch (error) {
            return { ok: false, error: 'Réseau : ' + (error.message || 'reprise indisponible') };
        }
    }

    _prepareHash(index) {
        if (!this.pendingHashes.has(index)) {
            const start = index * CHUNK_SIZE;
            const promise = this._digest(this.file.slice(start, start + CHUNK_SIZE));
            // A speculative digest may fail before its sending worker starts.
            promise.catch(() => {});
            this.pendingHashes.set(index, promise);
        }
        return this.pendingHashes.get(index);
    }

    async _sendChunk(index, onProgress, peekNext) {
        const start = index * CHUNK_SIZE;
        const end = Math.min(start + CHUNK_SIZE, this.file.size);
        const chunkData = this.file.slice(start, end);
        let chunkHash;
        try {
            if (chunkBudget) {
                chunkHash = await this._prepareHash(index);
            } else {
                chunkHash = await this._digest(chunkData);
            }
        } catch {
            return { ok: false, fatal: true, error: 'Le navigateur ne peut pas calculer le hash SHA-256.' };
        }
        if (this.status !== 'uploading') return { ok: false, fatal: true };
        return new Promise(resolve => {
            const xhr = new XMLHttpRequest();
            this.abortRequests.add(xhr);
            xhr.open('POST', ENDPOINT, true);
            xhr.withCredentials = true;
            xhr.setRequestHeader('Content-Type', 'application/octet-stream');
            xhr.setRequestHeader('X-Chunk-Index', String(index));
            xhr.setRequestHeader('X-Total-Chunks', String(this.totalChunks));
            xhr.setRequestHeader('X-File-Name', encodeURIComponent(this.file.name));
            xhr.setRequestHeader('X-File-Id', this.id);
            xhr.setRequestHeader('X-Folder-Id', String(this.folderId));
            xhr.setRequestHeader('X-File-Size', String(this.file.size));
            xhr.setRequestHeader('X-Chunk-Sha256', chunkHash);
            xhr.setRequestHeader('X-CSRF-Token', document.querySelector('meta[name="csrf-token"]')?.content || '');
            xhr.upload.onprogress = event => {
                if (event.lengthComputable) {
                    const loaded = Math.min(event.loaded, end - start);
                    this._recordSent(index, loaded);
                    this.activeChunkBytes.set(index, loaded);
                    this._updateProgress();
                }
            };
            xhr.onload = () => {
                this.abortRequests.delete(xhr);
                this.activeChunkBytes.delete(index);
                let data = null;
                try { data = JSON.parse(xhr.responseText || '{}'); } catch {}
                if (xhr.status >= 200 && xhr.status < 300 && data?.success) {
                    resolve({ ok: true, data });
                    return;
                }
                const error = data?.error || `Erreur serveur (${xhr.status})`;
                const wait = xhr.getResponseHeader('Retry-After');
                const retryMs = !wait ? 0 : /^\d+$/.test(wait) ? Number(wait) * 1000 : Math.max(0, Date.parse(wait) - Date.now());
                resolve({ ok: false, error, retryMs, fatal: [400, 401, 403, 404, 409, 410, 413, 415, 422].includes(xhr.status) });
            };
            xhr.onerror = () => {
                this.abortRequests.delete(xhr);
                this.activeChunkBytes.delete(index);
                resolve({ ok: false, error: 'Connexion interrompue. Nouvelle tentative…', fatal: false });
            };
            xhr.onabort = () => {
                this.abortRequests.delete(xhr);
                this.activeChunkBytes.delete(index);
                resolve({ ok: false, error: 'Transfert interrompu', fatal: this.status !== 'cancelled' });
            };
            xhr.send(chunkData);
            const next = peekNext?.();
            if (chunkBudget && Number.isInteger(next)) this._prepareHash(next);
        });
    }

    async _waitForFinalization(onProgress) {
        let lastServerActivity = Date.now();
        while (this.status === 'finalizing') {
            const pollController = new AbortController();
            const pollTimeout = window.setTimeout(() => pollController.abort(), 15000);
            try {
                const response = await fetch(PROGRESS_ENDPOINT, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store',
                    signal: pollController.signal,
                    headers: {
                        'Content-Type': 'application/json', 'Accept': 'application/json',
                        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    },
                    body: JSON.stringify({ file_id: this.id }),
                });
                window.clearTimeout(pollTimeout);
                const data = await response.json();
                if (this.status === 'cancelled') return;
                if ([401, 403, 404, 410].includes(response.status)) {
                    this.status = 'error';
                    this.error = data?.error || 'Le transfert a expiré. Sélectionnez à nouveau le fichier.';
                    forgetResumeTransfer(this.id);
                    await this._cleanupRemote();
                    onProgress(this);
                    return;
                }
                if (response.ok && data?.success) {
                    if (data.complete) {
                        this.status = 'done';
                        this.progress = 100;
                        forgetResumeTransfer(this.id);
                        onProgress(this);
                        return;
                    }
                    if (data.state === 'failed') {
                        this.status = 'error';
                        this.error = data.error || 'La finalisation a échoué. Les morceaux sont conservés pendant 10 minutes. Relancez l’envoi depuis cette liste.';
                        onProgress(this);
                        return;
                    }
                    if (data.state === 'cancelled') {
                        this.status = 'cancelled';
                        await this._cleanupRemote();
                        onProgress(this);
                        return;
                    }
                    this.phase = data.phase || data.state || 'queued';
                    if (Number(data.updated_at) > 0) lastServerActivity = Number(data.updated_at) * 1000;
                    this.progress = Math.max(90, Math.min(99, Number(data.progress) || 90));
                    this.error = data.state === 'retry_wait'
                        ? (data.error || 'Finalisation en attente d’une nouvelle tentative automatique.')
                        : null;
                    onProgress(this);
                }
            } catch {
                window.clearTimeout(pollTimeout);
            }
            if (Date.now() - lastServerActivity > FINALIZE_IDLE_TIMEOUT_MS) {
                this.status = 'error';
                this.error = 'Le serveur ne signale plus de progrès depuis 5 minutes. Les morceaux restent conservés jusqu’à expiration (10 minutes). Relancez l’envoi depuis cette liste.';
                onProgress(this);
                return;
            }
            await new Promise(resolve => setTimeout(resolve, 1500));
        }
    }

    stop() {
        this.status = 'cancelled';
        for (const xhr of this.abortRequests) xhr.abort();
        this.abortRequests.clear();
    }

    async _cleanupRemote() {
        return deleteTransfer(this.id);
    }
}

async function deleteTransfer(id) {
    try {
        const response = await fetch(CANCEL_ENDPOINT, {
            method: 'POST', credentials: 'same-origin', keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify({ file_id: id }),
        });
        const data = await response.json();
        if (!response.ok || !data.success) throw new Error();
        forgetResumeTransfer(id);
        if (data.state === 'complete') showToast('Ce fichier est déjà enregistré dans vos fichiers.', 'info');
        return true;
    } catch {
        showToast('Suppression impossible. Réessayez.', 'error');
        return false;
    }
}

// ── Queue Manager ─────────────────────────────────────────────
class UploadQueue {
    constructor(concurrent = CONCURRENT) {
        this.items = [];
        this.concurrent = concurrent;
        this.running = 0;
        this.onUpdate = null;
    }

    add(file, folderId, resumeSession = findResumeTransfer(file)) {
        if (file.size > MAX_FILE) {
            showToast(file.name + ' dépasse 100 Go', 'error');
            return null;
        }
        if (file.size === 0) {
            showToast(file.name + ' : fichier vide', 'error');
            return null;
        }
        if (resumeSession && this.items.some(item => item.id === resumeSession.id)) return null;
        const item = new UploadItem(file, this.items.length, folderId, resumeSession);
        this.items.push(item);
        return item;
    }

    remove(item) {
        this.items = this.items.filter(entry => entry !== item);
        this.items.forEach((entry, index) => entry.index = index);
    }

    async startAll(onUpdate) {
        if (chunkBudget && !chunkBudget.active) chunkBudget.reset();
        this.paused = false;
        this.onUpdate = onUpdate;
        const pending = this.items.filter(i => i.status === 'pending' || i.status === 'error');
        for (const item of pending) {
            item.status = 'pending';
            item.uploaded = 0;
            item.progress = 0;
            item.retries = 0;
        }
        const workerCount = Math.min(this.concurrent, pending.length);
        await Promise.all(Array.from({ length: workerCount }, () => this._runWorker()));
    }

    async _runWorker() {
        while (!this.paused) {
            const next = this.items.find(i => i.status === 'pending');
            if (!next) return;
            this.running++;
            try {
                await next.upload(() => this.onUpdate && this.onUpdate(this));
            } finally {
                this.running--;
                this.onUpdate && this.onUpdate(this);
            }
        }
    }

    pauseAll() {
        this.paused = true;
        for (const item of this.items) {
            if (item.status === 'uploading') item.stop();
        }
    }

    get globalProgress() {
        const active = this.items.filter(i => i.status !== 'cancelled');
        if (active.length === 0) return { pct: 0, uploaded: 0, total: 0, speed: 0, done: 0, errors: 0 };
        const total = active.reduce((sum, item) => sum + item.file.size, 0);
        const weightedProgress = active.reduce((sum, item) => sum + (item.file.size * item.progress / 100), 0);
        const uploaded = active.reduce((sum, item) => sum + item.uploaded, 0);
        const speed = active.filter(i => i.status === 'uploading').reduce((sum, item) => sum + item.speed, 0);
        return {
            pct: total > 0 ? (weightedProgress / total) * 100 : 0,
            uploaded, total, speed,
            done: active.filter(item => item.status === 'done').length,
            errors: active.filter(item => item.status === 'error').length,
            total_files: active.length,
        };
    }
}

// ── DOM ───────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    const dropZone       = document.getElementById('dropZone');
    const fileInput      = document.getElementById('fileInput');
    const chooseFilesBtn = document.getElementById('chooseFilesBtn');
    const resumeList = document.getElementById('resumeList');
    const resumeFileInput = document.getElementById('resumeFileInput');
    const uploadResumeNotice = document.getElementById('uploadResumeNotice');
    const folderSelect = document.getElementById('folderSelect');
    const inlineFolderForm = document.getElementById('inlineFolderForm');
    const inlineFolderName = document.getElementById('inlineFolderName');
    const inlineFolderParent = document.getElementById('inlineFolderParent');
    const inlineFolderStatus = document.getElementById('inlineFolderStatus');
    const createInlineFolderBtn = document.getElementById('createInlineFolderBtn');
    const toggleInlineFolderForm = document.getElementById('toggleInlineFolderForm');
    const fileQueue      = document.getElementById('fileQueue');
    const uploadBtn      = document.getElementById('uploadBtn');
    const uploadZoneDisabledMessage = document.getElementById('uploadZoneDisabledMessage');
    const cancelBtn      = document.getElementById('cancelBtn');
    const clearBtn       = document.getElementById('clearBtn');
    const globalProg     = document.getElementById('globalProgress');
    const globalBar      = document.getElementById('globalProgressBar');
    const globalPercent  = document.getElementById('globalProgressPercent');
    const globalLabel    = document.getElementById('globalProgressLabel');
    const globalInfo     = document.getElementById('globalProgressInfo');

    const queue = new UploadQueue();
    let isUploading = false;
    let uploadsDisabled = document.querySelector('.card-modern[data-uploads-disabled]')?.dataset.uploadsDisabled === '1';
    const uploadDisabledNotice = document.getElementById('uploadDisabledNotice');

    function showUploadDisabledMessage() {
        showToast('Les uploads sont temporairement désactivés par l’administrateur.', 'error');
    }

    function updateUploadControlStates() {
        const noFiles = queue.items.length === 0;
        if (chooseFilesBtn) {
            chooseFilesBtn.disabled = false;
            chooseFilesBtn.setAttribute('aria-disabled', uploadsDisabled ? 'true' : 'false');
            chooseFilesBtn.classList.toggle('upload-disabled-action', uploadsDisabled);
        }
        uploadBtn.disabled = isUploading || (!uploadsDisabled && noFiles);
        uploadBtn.setAttribute('aria-disabled', uploadsDisabled || isUploading || noFiles ? 'true' : 'false');
        uploadBtn.classList.toggle('upload-disabled-action', uploadsDisabled);
    }

    let transfers = [];
    let selectedTransfer = null;
    let requestVersion = 0;
    const pausedFiles = new Map();
    pruneHandles();
    window.setInterval(pruneHandles, 60000);

    function renderResumeNotice() {
        const visible = transfers.filter(t => t.deadline > Date.now() && !queue.items.some(item => item.id === t.id));
        uploadResumeNotice.hidden = visible.length === 0;
        resumeList.innerHTML = visible.map(t => `
            <div class="d-flex align-items-center flex-wrap gap-2 py-2 border-top" data-transfer="${t.id}">
                <div class="flex-grow-1" style="min-width:0;flex-basis:15rem;overflow-wrap:anywhere">
                    <strong>${escapeHtml(t.name || 'Fichier indisponible')}</strong>
                    <div class="small text-muted">${fmtBytes(t.size)} · ${t.received}/${t.totalChunks} morceaux · Suppression dans <b data-countdown></b></div>
                </div>
                <button type="button" class="btn-modern btn-outline-modern btn-sm" data-resume ${!t.name || isUploading || uploadsDisabled ? 'disabled' : ''}>Reprendre</button>
                <button type="button" class="btn-modern btn-danger-modern btn-sm" data-delete>Supprimer</button>
            </div>`).join('');
        updateCountdowns();
    }

    function updateCountdowns() {
        for (const row of resumeList.children) {
            const transfer = transfers.find(t => t.id === row.dataset.transfer);
            if (!transfer) continue;
            const seconds = Math.max(0, Math.ceil((transfer.deadline - Date.now()) / 1000));
            row.querySelector('[data-countdown]').textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
            if (!seconds) {
                pausedFiles.delete(transfer.id);
                forgetResumeTransfer(transfer.id);
                row.hidden = true;
                row.classList.remove('d-flex');
            }
        }
        uploadResumeNotice.hidden = !resumeList.querySelector('[data-transfer]:not([hidden])');
    }

    async function refreshTransfers() {
        const version = ++requestVersion;
        try {
            const response = await fetch('/php/upload_list.php', { cache: 'no-store', credentials: 'same-origin' });
            const data = await response.json();
            if (version !== requestVersion || !response.ok || !data.success) return;
            transfers = data.transfers.map(t => ({ ...t, deadline: Date.now() + t.remaining * 1000 }));
            renderResumeNotice();
        } catch {
            // Le compteur local continue même si la connexion est interrompue.
        }
    }

    function resumeFile(file, transfer) {
        if (!file || !transfer) return;
        if (transfer.deadline <= Date.now()) return showToast('Le délai de reprise a expiré.', 'error');
        if (file.name.normalize('NFC') !== transfer.name || file.size !== transfer.size) {
            return showToast('Choisissez le fichier d’origine, de même nom et de même taille.', 'error');
        }
        if (isUploading || uploadsDisabled) return;
        if (!queue.add(file, transfer.folderId, transfer)) return;
        pausedFiles.delete(transfer.id);
        render();
        renderResumeNotice();
        if (!queue.items.some(item => item.id !== transfer.id && ['pending', 'error'].includes(item.status))) uploadBtn.click();
        else showToast('Reprise ajoutée à la file. Lancez le transfert pour continuer.', 'info');
    }

    resumeFileInput.addEventListener('change', () => {
        resumeFile(resumeFileInput.files[0], selectedTransfer);
        resumeFileInput.value = '';
    });
    resumeList.addEventListener('click', async event => {
        const button = event.target.closest('button');
        if (!button) return;
        const id = button.closest('[data-transfer]').dataset.transfer;
        const transfer = transfers.find(t => t.id === id);
        if (!transfer) return;
        if (button.hasAttribute('data-delete')) {
            button.disabled = true;
            if (await deleteTransfer(id)) {
                pausedFiles.delete(id);
                transfers = transfers.filter(t => t.id !== id);
                renderResumeNotice();
            } else button.disabled = false;
            return;
        }
        button.disabled = true;
        const file = pausedFiles.get(id) || await restoreSource(transfer);
        button.disabled = false;
        if (!transfers.some(t => t.id === id) || isUploading || uploadsDisabled) return;
        if (file) resumeFile(file, transfer);
        else {
            showToast('Accès au fichier indisponible. Sélectionnez le fichier d’origine pour reprendre.', 'info');
            selectedTransfer = transfer;
            resumeFileInput.click();
        }
    });

    function initFolderPicker(select) {
        if (!select) return null;
        const picker = document.createElement('div');
        picker.className = 'folder-picker';
        picker.innerHTML = `
            <button type="button" class="folder-picker-trigger" role="combobox" aria-haspopup="listbox" aria-expanded="false" aria-controls="folderPickerList">
                <i class="bi bi-folder2-open" aria-hidden="true"></i><span></span><i class="bi bi-chevron-down" aria-hidden="true"></i>
            </button>
            <div class="folder-picker-panel" hidden>
                <label class="visually-hidden" for="folderPickerSearch">Rechercher un dossier</label>
                <input id="folderPickerSearch" class="form-control-modern" type="search" placeholder="Rechercher un dossier" autocomplete="off">
                <div id="folderPickerList" class="folder-picker-list" role="listbox"></div>
                <button type="button" class="folder-picker-create"><i class="bi bi-folder-plus" aria-hidden="true"></i> Nouveau dossier</button>
            </div>`;
        select.insertAdjacentElement('afterend', picker);
        select.classList.add('visually-hidden');
        select.tabIndex = -1;
        const trigger = picker.querySelector('.folder-picker-trigger');
        const panel = picker.querySelector('.folder-picker-panel');
        const search = picker.querySelector('input');
        const list = picker.querySelector('.folder-picker-list');
        let activeIndex = 0;
        const options = () => Array.from(select.options);
        const labelFor = option => option.textContent.trim().replace(/^[\s↳]+/, '') || 'Racine';
        const close = () => { panel.hidden = true; trigger.setAttribute('aria-expanded', 'false'); };
        const choose = option => {
            select.value = option.value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            trigger.querySelector('span').textContent = labelFor(option);
            close(); trigger.focus();
        };
        const render = () => {
            const needle = search.value.trim().toLocaleLowerCase('fr');
            const matches = options().filter(option => labelFor(option).toLocaleLowerCase('fr').includes(needle));
            activeIndex = Math.min(activeIndex, Math.max(0, matches.length - 1));
            list.replaceChildren(...matches.map((option, index) => {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'folder-picker-option'; button.setAttribute('role', 'option');
                button.setAttribute('aria-selected', option.value === select.value ? 'true' : 'false');
                const depth = Math.min(Number(option.dataset.depth) || 0, 8);
                button.style.setProperty('--depth', String(depth));
                const icon = document.createElement('i');
                icon.className = 'bi ' + (option.value === select.value ? 'bi-check-circle-fill' : 'bi-folder');
                icon.setAttribute('aria-hidden', 'true');
                const label = document.createElement('span');
                label.textContent = label.title = labelFor(option);
                button.append(icon, label);
                button.addEventListener('click', () => choose(option));
                if (index === activeIndex) button.dataset.active = 'true';
                return button;
            }));
            if (!matches.length) list.innerHTML = '<p class="folder-picker-empty">Aucun dossier</p>';
            trigger.querySelector('span').textContent = labelFor(select.selectedOptions[0] || options()[0]);
            return matches;
        };
        const open = () => { panel.hidden = false; trigger.setAttribute('aria-expanded', 'true'); render(); search.focus(); };
        trigger.addEventListener('click', () => panel.hidden ? open() : close());
        trigger.addEventListener('keydown', event => { if (['ArrowDown', 'Enter', ' '].includes(event.key)) { event.preventDefault(); open(); } });
        search.addEventListener('input', () => { activeIndex = 0; render(); });
        search.addEventListener('keydown', event => {
            const matches = render();
            if (event.key === 'Escape') { close(); trigger.focus(); }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') { event.preventDefault(); activeIndex = (activeIndex + (event.key === 'ArrowDown' ? 1 : -1) + matches.length) % Math.max(matches.length, 1); render(); }
            if (event.key === 'Enter' && matches[activeIndex]) { event.preventDefault(); choose(matches[activeIndex]); }
        });
        picker.querySelector('.folder-picker-create').addEventListener('click', () => { close(); toggleInlineFolderForm?.click(); });
        document.addEventListener('click', event => { if (!picker.contains(event.target)) close(); });
        select.addEventListener('change', render);
        render();
        return { refresh: render };
    }

    const folderPicker = initFolderPicker(folderSelect);

    function setUploadAvailability(disabled) {
        uploadsDisabled = Boolean(disabled);
        uploadDisabledNotice.hidden = !uploadsDisabled;
        if (uploadZoneDisabledMessage) uploadZoneDisabledMessage.hidden = !uploadsDisabled;
        fileInput.disabled = uploadsDisabled;
        dropZone.classList.toggle('upload-disabled', uploadsDisabled);
        dropZone.setAttribute('aria-disabled', uploadsDisabled ? 'true' : 'false');
        updateUploadControlStates();
    }

    async function refreshUploadAvailability() {
        try {
            const response = await fetch('/php/upload_status.php', {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
                credentials: 'same-origin',
            });
            if (!response.ok) return;
            const status = await response.json();
            const wasEnabled = !uploadsDisabled;
            setUploadAvailability(Boolean(status.uploads_disabled));
            if (status.uploads_disabled && wasEnabled) {
                queue.pauseAll();
                showToast('Les uploads viennent d’être désactivés. Le transfert en cours est interrompu.', 'error');
                if (isUploading) globalLabel.textContent = 'Uploads désactivés par l’administrateur';
                render();
            }
        } catch (e) {
            // Une erreur ponctuelle de statut ne désactive pas l’upload; le serveur reste l’autorité.
        }
    }

    setUploadAvailability(uploadsDisabled);
    refreshUploadAvailability();
    window.setInterval(refreshUploadAvailability, 3000);

    ['dragenter','dragover'].forEach(e => dropZone.addEventListener(e, ev => {
        ev.preventDefault(); dropZone.classList.add('dragover');
    }));
    ['dragleave','drop'].forEach(e => dropZone.addEventListener(e, ev => {
        ev.preventDefault(); dropZone.classList.remove('dragover');
    }));
    dropZone.addEventListener('drop', async e => {
        const files = Array.from(e.dataTransfer.files);
        const items = Array.from(e.dataTransfer.items || []).filter(item => item.kind === 'file');
        // Les références doivent être demandées avant le premier await de l’événement.
        await Promise.all(items.map(async (item, index) => {
            try {
                const handle = await item.getAsFileSystemHandle?.();
                if (handle?.kind === 'file' && handle.name === files[index]?.name) sourceHandles.set(files[index], handle);
            } catch { /* La sélection classique reste disponible. */ }
        }));
        addFiles(files);
    });
    dropZone.addEventListener('click', event => {
        if (!uploadsDisabled || (event.target instanceof Element && event.target.closest('button'))) return;
        showUploadDisabledMessage();
    });
    chooseFilesBtn?.addEventListener('click', async event => {
        event.stopPropagation();
        if (uploadsDisabled) showUploadDisabledMessage();
        else if (window.showOpenFilePicker && window.isSecureContext) {
            try {
                const handles = await window.showOpenFilePicker({ multiple: true });
                const files = await Promise.all(handles.map(async handle => {
                    const file = await handle.getFile();
                    sourceHandles.set(file, handle);
                    return file;
                }));
                addFiles(files);
            } catch (error) {
                if (error.name !== 'AbortError') fileInput.click();
            }
        } else fileInput.click();
    });
    fileInput.addEventListener('click', event => {
        if (!event.isTrusted || !chooseFilesBtn || !window.showOpenFilePicker || !window.isSecureContext) return;
        event.preventDefault();
        chooseFilesBtn.click();
    });
    fileInput.addEventListener('change', () => { addFiles(Array.from(fileInput.files)); fileInput.value = ''; });

    toggleInlineFolderForm?.addEventListener('click', () => {
        const opening = inlineFolderForm.hidden;
        inlineFolderForm.hidden = !opening;
        toggleInlineFolderForm.setAttribute('aria-expanded', opening ? 'true' : 'false');
        if (opening) {
            inlineFolderParent.value = folderSelect?.value || '0';
            inlineFolderName.focus();
        }
    });
    document.getElementById('cancelInlineFolder')?.addEventListener('click', () => {
        inlineFolderForm.hidden = true;
        toggleInlineFolderForm?.setAttribute('aria-expanded', 'false');
        inlineFolderStatus.textContent = '';
    });
    inlineFolderForm?.addEventListener('submit', async event => {
        event.preventDefault();
        const name = inlineFolderName.value.trim();
        if (!name) { inlineFolderName.focus(); return; }
        createInlineFolderBtn.disabled = true;
        inlineFolderStatus.textContent = 'Création du dossier…';
        try {
            const response = await fetch('/php/create_folder.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body: JSON.stringify({ name, parent_id: Number(inlineFolderParent.value) || 0 }),
            });
            const result = await response.json();
            if (!response.ok || !result.success || !result.folder) throw new Error(result.error || 'Création impossible.');
            const folder = result.folder;
            const parentOption = Array.from(folderSelect.options).find(option => option.value === String(folder.parent_id)) || folderSelect.options[0];
            const depth = folder.parent_id > 0 ? (Number(parentOption.dataset.depth) || 0) + 1 : 0;
            const label = (depth ? String.fromCharCode(0x3000).repeat(Math.min(depth, 8)) + '↳ ' : '') + folder.name;
            for (const select of [folderSelect, inlineFolderParent]) {
                if (!Array.from(select.options).some(option => option.value === String(folder.id))) {
                    const option = new Option(label, String(folder.id));
                    option.dataset.depth = String(depth);
                    option.dataset.parentId = String(folder.parent_id);
                    select.add(option);
                }
            }
            folderSelect.value = String(folder.id);
            folderPicker?.refresh();
            inlineFolderParent.value = String(folder.id);
            inlineFolderName.value = '';
            inlineFolderForm.hidden = true;
            toggleInlineFolderForm.setAttribute('aria-expanded', 'false');
            inlineFolderStatus.textContent = 'Dossier créé et sélectionné.';
            showToast('Dossier créé. Les fichiers en attente sont conservés.', 'success');
        } catch (error) {
            inlineFolderStatus.textContent = error.message || 'Création impossible.';
        } finally {
            createInlineFolderBtn.disabled = false;
        }
    });

    function addFiles(files) {
        if (uploadsDisabled) {
            showToast('Les uploads sont temporairement désactivés.', 'error');
            return;
        }
        let resumed = 0;
        files.forEach(file => {
            const item = queue.add(file, 0);
            if (item?.resumeSession) resumed++;
        });
        if (resumed > 0) showToast(`${resumed} transfert(s) prêt(s) à reprendre`, 'info');
        renderResumeNotice();
        render();
    }

    function transferText(item) {
        const eta = fmtETA(item.eta);
        return `${fmtBytes(item.uploaded)} / ${fmtBytes(item.file.size)} · ${fmtBytes(item.confirmedBytes)} confirmés · ${fmtSpeed(item.speed)}${eta ? ' · ' + eta : ''}`;
    }

    function render() {
        if (queue.items.length === 0) {
            fileQueue.innerHTML = '';
            clearBtn.style.display = 'none';
            updateUploadControlStates();
            return;
        }
        clearBtn.style.display = isUploading ? 'none' : '';
        updateUploadControlStates();

        fileQueue.innerHTML = queue.items.map((item, i) => {
            const ext = fileExt(item.file.name);
            const icon = fileIcon(ext);
            const statusBadge = statusHTML(item);
            const progressBar = item.status === 'uploading' || item.status === 'finalizing' || item.status === 'done'
                ? `<div class="progress-modern" style="height:4px;margin-top:6px;"><div class="progress-bar-modern" style="width:${item.progress.toFixed(1)}%"></div></div>`
                : '';
            const meta = item.status === 'uploading'
                ? `<span class="upload-meta">${transferText(item)}</span>`
                : item.status === 'finalizing'
                ? `<span class="upload-meta">${uploadPhaseLabel(item.phase)} (${item.progress.toFixed(1)} %)${item.error ? ' · ' + escapeHtml(item.error) : ''}</span>`
                : item.status === 'done'
                ? `<span class="upload-meta" style="color:var(--success);">${fmtBytes(item.file.size)} · Terminé</span>`
                : item.status === 'error'
                ? `<span class="upload-meta" style="color:var(--danger);">${escapeHtml(item.error)}</span>`
                : item.resumeSession
                ? `<span class="upload-meta">${fmtBytes(item.file.size)} · Reprise prête</span>`
                : `<span class="upload-meta">${fmtBytes(item.file.size)}</span>`;

            const removeBtn = item.status !== 'done'
                ? `<button type="button" class="btn-modern btn-ghost btn-sm" data-remove="${item.id}" aria-label="Retirer ce fichier et supprimer les morceaux" title="Retirer et supprimer"><i class="bi bi-x-lg"></i></button>`
                : '';

            return `
                <div class="upload-queue-item status-${item.status}">
                    <div class="upload-queue-icon"><i class="${icon}"></i></div>
                    <div class="upload-queue-info">
                        <div class="upload-queue-name">${escapeHtml(item.file.name)}</div>
                        <div class="upload-queue-meta">${meta}${progressBar}</div>
                    </div>
                    <div class="upload-queue-status">${statusBadge}</div>
                    <div class="upload-queue-actions">${removeBtn}</div>
                </div>
            `;
        }).join('');
    }

    function statusHTML(item) {
        switch (item.status) {
            case 'pending':    return '<span class="badge-modern badge-primary"><i class="bi bi-clock"></i></span>';
            case 'uploading':  return '<span class="badge-modern badge-warning"><i class="bi bi-arrow-repeat spin"></i></span>';
            case 'finalizing': return '<span class="badge-modern badge-warning" title="Vérification et chiffrement"><i class="bi bi-shield-lock spin"></i></span>';
            case 'done':       return '<span class="badge-modern badge-success"><i class="bi bi-check-lg"></i></span>';
            case 'error':      return '<span class="badge-modern badge-danger"><i class="bi bi-exclamation-triangle"></i></span>';
            case 'cancelled':  return '<span class="badge-modern" style="background:var(--light-3);color:var(--text-muted);"><i class="bi bi-slash-circle"></i></span>';
            default: return '';
        }
    }

    async function removeFile(item) {
        const remote = item.status !== 'pending' || item.resumeSession;
        item.stop();
        queue.remove(item);
        forgetResumeTransfer(item.id);
        transfers = transfers.filter(t => t.id !== item.id);
        render();
        renderResumeNotice();
        if (!queue.items.length) globalProg.style.display = 'none';
        if (remote) {
            await deleteTransfer(item.id);
            await refreshTransfers();
        }
    }

    fileQueue.addEventListener('click', event => {
        const button = event.target.closest('[data-remove]');
        const item = queue.items.find(entry => entry.id === button?.dataset.remove);
        if (item) void removeFile(item);
    });

    uploadBtn.addEventListener('click', async () => {
        if (uploadsDisabled) {
            showToast('Les uploads sont temporairement désactivés.', 'error');
            return;
        }
        if (queue.items.length === 0) return;

        const folderEl = document.getElementById('folderSelect');
        const folderId = folderEl ? parseInt(folderEl.value) || 0 : 0;
        queue.items.forEach(item => {
            if (!item.keepResumeDestination) item.folderId = folderId;
        });
        if (folderSelect) folderSelect.disabled = true;
        if (toggleInlineFolderForm) toggleInlineFolderForm.disabled = true;

        isUploading = true;
        renderResumeNotice();
        uploadBtn.style.display = 'none';
        cancelBtn.style.display = '';
        clearBtn.style.display = 'none';
        globalProg.style.display = '';

        const updateProgress = (full = false) => {
            const now = performance.now();
            for (const item of queue.items) {
                if (item.status !== 'uploading') continue;
                item.sampleSpeed(now);
                if (full) continue;
                const row = fileQueue.children[item.index];
                const meta = row?.querySelector('.upload-meta');
                const bar = row?.querySelector('.progress-bar-modern');
                if (meta) meta.textContent = transferText(item);
                if (bar) bar.style.width = item.progress.toFixed(1) + '%';
            }
            const g = queue.globalProgress;
            const pct = g.pct.toFixed(1) + '%';
            globalBar.style.width = pct;
            globalPercent.textContent = pct;
            const finalizingItem = queue.items.find(item => item.status === 'finalizing');
            globalLabel.textContent = finalizingItem
                ? uploadPhaseLabel(finalizingItem.phase) + '…'
                : g.done + g.errors < g.total_files
                ? `Envoi en cours (${g.done + g.errors}/${g.total_files})…`
                : 'Finalisation…';
            globalInfo.textContent = `${fmtBytes(g.uploaded)} / ${fmtBytes(g.total)}` + (g.speed ? ' · ' + fmtSpeed(g.speed) : '');
            if (full) render();
        };
        const timer = window.setInterval(updateProgress, 250);
        try {
            await queue.startAll(() => updateProgress(true));
        } finally {
            window.clearInterval(timer);
        }

        const g = queue.globalProgress;
        isUploading = false;
        if (folderSelect) folderSelect.disabled = false;
        if (toggleInlineFolderForm) toggleInlineFolderForm.disabled = false;
        cancelBtn.style.display = 'none';
        uploadBtn.style.display = '';
        updateUploadControlStates();

        if (queue.paused || !queue.items.length) {
            await refreshTransfers();
            for (const item of queue.items) {
                if (item.status !== 'cancelled') continue;
                if (!transfers.some(t => t.id === item.id)) {
                    item.status = 'pending';
                    item.resumeSession = { id: item.id, folderId: item.folderId };
                    item.keepResumeDestination = true;
                    continue;
                }
                pausedFiles.set(item.id, item.file);
                queue.remove(item);
            }
            globalProg.style.display = 'none';
            render();
            renderResumeNotice();
            return;
        }
        void refreshTransfers();
        if (uploadsDisabled) {
            globalLabel.textContent = 'Uploads désactivés par l’administrateur';
            globalInfo.textContent = 'Le transfert a été interrompu.';
            showToast('Les uploads ont été désactivés. Le transfert a été arrêté.', 'error');
            render();
            return;
        }

        globalBar.style.width = '100%';
        globalPercent.textContent = '100%';
        globalLabel.textContent = `Terminé : ${g.done} réussi(s), ${g.errors} erreur(s)`;

        if (g.done > 0) showToast(g.done === 1 ? 'Fichier envoyé.' : `${g.done} fichiers envoyés.`, 'success');
        if (g.errors > 0) showToast(`${g.errors} fichier(s) en erreur`, 'error');

        render();

        if (g.done > 0 && !g.errors && !queue.paused) {
            const completedFolder = queue.items.find(item => item.status === 'done')?.folderId || folderId;
            setTimeout(() => {
                if (isUploading || queue.items.some(item => item.status !== 'done')) return;
                window.location.href = '/php/download.php' + (completedFolder > 0 ? '?folder=' + completedFolder : '');
            }, 1500);
        }
    });

    cancelBtn.addEventListener('click', () => {
        queue.pauseAll();
        cancelBtn.style.display = 'none';
        globalLabel.textContent = 'Mise en pause…';
        showToast('Envoi suspendu. Les morceaux reçus restent disponibles pendant 10 minutes.', 'info');
    });

    clearBtn.addEventListener('click', () => {
        for (const item of [...queue.items]) {
            if (item.status === 'done') queue.remove(item);
            else void removeFile(item);
        }
        globalProg.style.display = 'none';
        globalBar.style.width = '0%';
        render();
    });

    window.addEventListener('beforeunload', event => {
        if (!isUploading) return;
        event.preventDefault();
        event.returnValue = '';
    });

    void refreshTransfers();
    window.setInterval(updateCountdowns, 1000);
    window.setInterval(() => { if (!document.hidden && !isUploading) void refreshTransfers(); }, 15000);
    render();
});
