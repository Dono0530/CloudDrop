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
const CHUNK_SIZE = Number(uploadConfig.chunk_size) || 10 * 1024 * 1024;
const MAX_FILE = Number(uploadConfig.max_file_size) || 100 * 1024 * 1024 * 1024;
const CONCURRENT = Math.max(1, Number(uploadConfig.concurrent_limit) || 2);
const ALLOWED_EXTENSIONS = new Set((uploadConfig.allowed_extensions || []).map(ext => String(ext).toLowerCase()));
const FILE_ICON_CLASSES = readJsonConfig('fileIconConfig');
const MAX_RETRIES = 3;
const ENDPOINT = '/php/upload_chunk.php';
const RESUME_ENDPOINT = '/php/upload_resume.php';
const RESUME_STORAGE_KEY = 'clouddrop-upload-resume-v1';
const RESUME_TTL_MS = Math.max(60, Number(uploadConfig.resume_ttl_seconds) || 300) * 1000;
const RESUME_OWNER_ID = Math.max(0, Number(uploadConfig.user_id) || 0);

function resumeStorageKey() {
    return `${RESUME_STORAGE_KEY}:${RESUME_OWNER_ID}`;
}

function validResumeTransfer(value) {
    return value && typeof value === 'object'
        && /^[a-f0-9]{32}$/.test(String(value.id || ''))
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

function fileExt(name) {
    return name.split('.').pop().toLowerCase();
}

function fileIcon(ext) {
    return FILE_ICON_CLASSES[ext] || 'bi bi-file-earmark-fill';
}

function escapeHtml(t) { const d = document.createElement('div'); d.textContent = t; return d.innerHTML; }

// ── UploadItem ────────────────────────────────────────────────
class UploadItem {
    constructor(file, index, folderId, resumeSession = null) {
        this.file = file;
        this.index = index;
        this.resumeSession = resumeSession;
        this.keepResumeDestination = resumeSession !== null;
        this.folderId = resumeSession ? resumeSession.folderId : (folderId || 0);
        this.id = resumeSession?.id || Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
        this.totalChunks = Math.ceil(file.size / CHUNK_SIZE);
        this.uploaded = 0;
        this.status = 'pending';
        this.error = null;
        this.speed = 0;
        this.eta = 0;
        this.progress = 0;
        this.startTime = 0;
        this.retries = 0;
        this.abortController = null;
    }

    async upload(onProgress) {
        this.status = 'uploading';
        this.startTime = Date.now();
        const receivedChunks = new Set();

        // Le fichier reste dans le navigateur : on mémorise uniquement les
        // caractéristiques nécessaires pour retrouver le transfert temporaire.
        persistResumeTransfer(this);
        if (this.resumeSession) {
            const resumed = await this._loadResumeState();
            if (!resumed.ok) {
                if (resumed.clear) forgetResumeTransfer(this.id);
                this.status = 'error';
                this.error = resumed.error;
                onProgress(this);
                return;
            }
            if (resumed.complete) {
                this.uploaded = this.file.size;
                this.progress = 100;
                this.status = 'done';
                forgetResumeTransfer(this.id);
                onProgress(this);
                return;
            }
            resumed.received.forEach(index => receivedChunks.add(index));
            this._setProgressFromChunks(receivedChunks);
            persistResumeTransfer(this);
            onProgress(this);
        }

        let chunk = 0;

        while (chunk < this.totalChunks && this.status === 'uploading') {
            if (receivedChunks.has(chunk)) {
                chunk++;
                continue;
            }
            const result = await this._sendChunk(chunk);
            if (!result.ok) {
                if (this.status === 'cancelled') {
                    onProgress(this);
                    return;
                }
                if (result.fatal) {
                    this.status = 'error';
                    this.error = result.error;
                    onProgress(this);
                    return;
                }
                if (this.retries < MAX_RETRIES) {
                    this.retries++;
                    await new Promise(r => setTimeout(r, 1000 * this.retries));
                    continue;
                }
                this.status = 'error';
                this.error = result.error || ('Échec après ' + MAX_RETRIES + ' tentatives');
                onProgress(this);
                return;
            }
            this.retries = 0;
            receivedChunks.add(chunk);
            chunk++;
            this._setProgressFromChunks(receivedChunks);
            const elapsed = (Date.now() - this.startTime) / 1000;
            this.speed = this.uploaded / elapsed;
            this.eta = (this.file.size - this.uploaded) / this.speed;
            persistResumeTransfer(this);
            onProgress(this);
        }

        if (this.status === 'uploading') {
            this.status = 'done';
            this.progress = 100;
            forgetResumeTransfer(this.id);
            onProgress(this);
        }
    }

    _setProgressFromChunks(chunks) {
        this.uploaded = Array.from(chunks).reduce((total, index) => {
            const start = index * CHUNK_SIZE;
            return total + Math.min(CHUNK_SIZE, this.file.size - start);
        }, 0);
        this.progress = (this.uploaded / this.file.size) * 100;
    }

    async _loadResumeState() {
        try {
            const response = await fetch(RESUME_ENDPOINT, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                body: JSON.stringify({
                    file_id: this.id,
                    name: this.file.name,
                    file_size: this.file.size,
                    total_chunks: this.totalChunks,
                    folder_id: this.folderId,
                }),
            });
            let data = null;
            try { data = await response.json(); } catch {}
            if (!response.ok || !data?.success) {
                const clear = [404, 409, 410].includes(response.status) || Boolean(data?.expired);
                return { ok: false, clear, error: data?.error || `Reprise impossible (${response.status})` };
            }
            if (data.complete) return { ok: true, complete: true, received: [] };
            if (!Array.isArray(data.received_chunks)) {
                return { ok: false, clear: false, error: 'Réponse de reprise invalide' };
            }
            const received = data.received_chunks.filter(index => Number.isInteger(index)
                && index >= 0 && index < this.totalChunks);
            return { ok: true, complete: false, received };
        } catch (error) {
            return { ok: false, clear: false, error: 'Réseau : ' + (error.message || 'reprise indisponible') };
        }
    }

    async _sendChunk(index) {
        const start = index * CHUNK_SIZE;
        const end   = Math.min(start + CHUNK_SIZE, this.file.size);
        const chunkData = this.file.slice(start, end);

        // Envoi binaire pur avec métadonnées dans les headers
        const headers = {
            'X-Chunk-Index': index,
            'X-Total-Chunks': this.totalChunks,
            'X-File-Name': encodeURIComponent(this.file.name),
            'X-File-Id': this.id,
            'X-Folder-Id': this.folderId,
            'X-File-Size': this.file.size,
            'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || '',
            'Content-Type': 'application/octet-stream',
        };

        try {
            this.abortController = new AbortController();
            const res = await fetch(ENDPOINT, {
                method: 'POST',
                body: chunkData,
                headers: headers,
                signal: this.abortController.signal,
            });
            this.abortController = null;

            if (!res.ok) {
                let msg = 'Erreur serveur (' + res.status + ')';
                try {
                    const errData = await res.json();
                    if (errData.error) msg = errData.error;
                } catch {}
                return { ok: false, error: msg, fatal: [400, 403, 413, 429, 503].includes(res.status) };
            }

            const data = await res.json();

            if (!data.success) {
                return { ok: false, error: data.error || 'Erreur inconnue', fatal: true };
            }

            return { ok: true, data };
        } catch (e) {
            this.abortController = null;
            if (this.status === 'cancelled' || e.name === 'AbortError') {
                return { ok: false, error: 'Transfert interrompu', fatal: true };
            }
            return { ok: false, error: 'Réseau : ' + e.message, fatal: false };
        }
    }

    cancel() {
        this.status = 'cancelled';
        if (this.abortController) this.abortController.abort();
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

    add(file, folderId) {
        if (file.size > MAX_FILE) {
            showToast(file.name + ' dépasse 100 Go', 'error');
            return null;
        }
        const ext = fileExt(file.name);
        if (ext && ALLOWED_EXTENSIONS.size > 0 && !ALLOWED_EXTENSIONS.has(ext)) {
            showToast(file.name + ' : type .' + ext + ' non autorisé', 'error');
            return null;
        }
        if (file.size === 0) {
            showToast(file.name + ' : fichier vide', 'error');
            return null;
        }
        const resumeSession = findResumeTransfer(file);
        const item = new UploadItem(file, this.items.length, folderId, resumeSession);
        this.items.push(item);
        return item;
    }

    remove(index) {
        if (this.items[index]) forgetResumeTransfer(this.items[index].id);
        this.items.splice(index, 1);
        this.items.forEach((it, i) => it.index = i);
    }

    clear() {
        this.items.forEach(item => forgetResumeTransfer(item.id));
        this.items = [];
    }

    async startAll(onUpdate) {
        this.onUpdate = onUpdate;
        const pending = this.items.filter(i => i.status === 'pending' || i.status === 'error');
        for (const item of pending) {
            item.status = 'pending';
            item.uploaded = 0;
            item.progress = 0;
            item.retries = 0;
        }
        await this._runNext();
        while (this.running > 0) {
            await new Promise(r => setTimeout(r, 100));
        }
    }

    async _runNext() {
        while (this.running < this.concurrent) {
            const next = this.items.find(i => i.status === 'pending');
            if (!next) break;
            this.running++;
            next.upload((item) => this.onUpdate && this.onUpdate(this)).then(() => {
                this.running--;
                this._runNext();
            }).catch(() => {
                this.running--;
                this._runNext();
            });
        }
    }

    cancelAll() {
        this.items.forEach(i => { if (i.status === 'uploading' || i.status === 'pending') i.cancel(); });
    }

    get globalProgress() {
        const active = this.items.filter(i => i.status !== 'cancelled');
        if (active.length === 0) return { pct: 0, uploaded: 0, total: 0, speed: 0, done: 0, errors: 0 };
        const total = active.reduce((s, i) => s + i.file.size, 0);
        const uploaded = active.reduce((s, i) => s + i.uploaded, 0);
        const speed = active.filter(i => i.status === 'uploading').reduce((s, i) => s + i.speed, 0);
        return {
            pct: total > 0 ? (uploaded / total) * 100 : 0,
            uploaded, total, speed,
            done: active.filter(i => i.status === 'done').length,
            errors: active.filter(i => i.status === 'error').length,
            total_files: active.length,
        };
    }
}

// ── DOM ───────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
    const dropZone       = document.getElementById('dropZone');
    const fileInput      = document.getElementById('fileInput');
    const chooseFilesBtn = document.getElementById('chooseFilesBtn');
    const resumeChooseFilesBtn = document.getElementById('resumeChooseFilesBtn');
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

    function renderResumeNotice() {
        if (uploadResumeNotice) uploadResumeNotice.hidden = readResumeTransfers().length === 0;
    }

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
                button.innerHTML = `<i class="bi ${option.value === select.value ? 'bi-check-circle-fill' : 'bi-folder'}" aria-hidden="true"></i><span title="${escapeHtml(labelFor(option))}">${escapeHtml(labelFor(option))}</span>`;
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
        fileInput.disabled = uploadsDisabled;
        if (chooseFilesBtn) chooseFilesBtn.disabled = uploadsDisabled;
        dropZone.classList.toggle('upload-disabled', uploadsDisabled);
        dropZone.setAttribute('aria-disabled', uploadsDisabled ? 'true' : 'false');
        uploadBtn.disabled = uploadsDisabled || isUploading || queue.items.length === 0;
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
                queue.cancelAll();
                showToast('Les uploads viennent d’être désactivés. Le transfert en cours est interrompu.', 'error');
                if (isUploading) globalLabel.textContent = 'Uploads désactivés par l’administrateur';
                render();
            }
        } catch (e) {
            // Une erreur ponctuelle de statut ne désactive pas l’upload; le serveur reste l’autorité.
        }
    }

    refreshUploadAvailability();
    window.setInterval(refreshUploadAvailability, 3000);

    ['dragenter','dragover'].forEach(e => dropZone.addEventListener(e, ev => {
        ev.preventDefault(); dropZone.classList.add('dragover');
    }));
    ['dragleave','drop'].forEach(e => dropZone.addEventListener(e, ev => {
        ev.preventDefault(); dropZone.classList.remove('dragover');
    }));
    dropZone.addEventListener('drop', e => { addFiles(Array.from(e.dataTransfer.files)); });
    chooseFilesBtn?.addEventListener('click', event => {
        event.stopPropagation();
        if (!uploadsDisabled) fileInput.click();
    });
    resumeChooseFilesBtn?.addEventListener('click', () => {
        if (!uploadsDisabled) fileInput.click();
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

    function render() {
        if (queue.items.length === 0) {
            fileQueue.innerHTML = '';
            clearBtn.style.display = 'none';
            uploadBtn.disabled = true;
            return;
        }
        clearBtn.style.display = isUploading ? 'none' : '';
        uploadBtn.disabled = isUploading || uploadsDisabled;

        fileQueue.innerHTML = queue.items.map((item, i) => {
            const ext = fileExt(item.file.name);
            const icon = fileIcon(ext);
            const statusBadge = statusHTML(item);
            const progressBar = item.status === 'uploading' || item.status === 'done'
                ? `<div class="progress-modern" style="height:4px;margin-top:6px;"><div class="progress-bar-modern" style="width:${item.progress.toFixed(1)}%"></div></div>`
                : '';
            const meta = item.status === 'uploading'
                ? `<span class="upload-meta">${fmtBytes(item.uploaded)} / ${fmtBytes(item.file.size)} · ${fmtSpeed(item.speed)} · ${fmtETA(item.eta)}</span>`
                : item.status === 'done'
                ? `<span class="upload-meta" style="color:var(--success);">${fmtBytes(item.file.size)} · Terminé</span>`
                : item.status === 'error'
                ? `<span class="upload-meta" style="color:var(--danger);">${escapeHtml(item.error)}</span>`
                : item.resumeSession
                ? `<span class="upload-meta">${fmtBytes(item.file.size)} · Reprise prête</span>`
                : `<span class="upload-meta">${fmtBytes(item.file.size)}</span>`;

            const removeBtn = (item.status === 'pending' || item.status === 'error') && !isUploading
                ? `<button class="btn-modern btn-ghost btn-sm" onclick="window._removeFile(${i})" title="Retirer"><i class="bi bi-x-lg"></i></button>`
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
            case 'done':       return '<span class="badge-modern badge-success"><i class="bi bi-check-lg"></i></span>';
            case 'error':      return '<span class="badge-modern badge-danger"><i class="bi bi-exclamation-triangle"></i></span>';
            case 'cancelled':  return '<span class="badge-modern" style="background:var(--light-3);color:var(--text-muted);"><i class="bi bi-slash-circle"></i></span>';
            default: return '';
        }
    }

    window._removeFile = function(i) { queue.remove(i); render(); };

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
        uploadBtn.style.display = 'none';
        cancelBtn.style.display = '';
        clearBtn.style.display = 'none';
        globalProg.style.display = '';

        await queue.startAll(() => {
            const g = queue.globalProgress;
            const pct = g.pct.toFixed(1) + '%';
            globalBar.style.width = pct;
            globalPercent.textContent = pct;
            globalLabel.textContent = g.done + g.errors < g.total_files
                ? `Envoi en cours (${g.done + g.errors}/${g.total_files})...`
                : 'Finalisation...';
            globalInfo.textContent = `${fmtBytes(g.uploaded)} / ${fmtBytes(g.total)} · ${fmtSpeed(g.speed)}`;
            render();
        });

        const g = queue.globalProgress;
        isUploading = false;
        if (folderSelect) folderSelect.disabled = false;
        if (toggleInlineFolderForm) toggleInlineFolderForm.disabled = false;
        cancelBtn.style.display = 'none';
        uploadBtn.style.display = '';
        uploadBtn.disabled = uploadsDisabled || queue.items.length === 0;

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

        if (g.done > 0) showToast(`${g.done} fichier(s) uploadé(s) avec succès`, 'success');
        if (g.errors > 0) showToast(`${g.errors} fichier(s) en erreur`, 'error');

        render();

        if (g.done > 0) {
            const completedFolder = queue.items.find(item => item.status === 'done')?.folderId || folderId;
            setTimeout(() => {
                window.location.href = '/php/download.php' + (completedFolder > 0 ? '?folder=' + completedFolder : '');
            }, 1500);
        }
    });

    cancelBtn.addEventListener('click', () => {
        queue.cancelAll();
        isUploading = false;
        if (folderSelect) folderSelect.disabled = false;
        if (toggleInlineFolderForm) toggleInlineFolderForm.disabled = false;
        cancelBtn.style.display = 'none';
        uploadBtn.style.display = '';
        globalLabel.textContent = 'Annulé';
        showToast('Upload interrompu. Vous pouvez le reprendre pendant cinq minutes.', 'info');
        render();
    });

    clearBtn.addEventListener('click', () => {
        queue.clear();
        globalProg.style.display = 'none';
        globalBar.style.width = '0%';
        render();
    });

    window.addEventListener('beforeunload', event => {
        if (!isUploading) return;
        event.preventDefault();
        event.returnValue = '';
    });

    renderResumeNotice();
    render();
});
