(() => {
    'use strict';
    const el = id => document.getElementById(id);
    const { csrf, stun, member } = el('transfer').dataset;
    const limit = 256 * 1024 * 1024;
    const connections = new Set();
    const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
    const show = (id, visible = true) => { el(id).hidden = !visible; };
    const status = text => { el('status').textContent = text; };
    const size = n => n < 1024 ? n + ' o' : n < 1048576
        ? (n / 1024).toLocaleString('fr', { maximumFractionDigits: 1 }) + ' Kio'
        : (n / 1048576).toLocaleString('fr', { maximumFractionDigits: 2 }) + ' Mio';
    const room = location.hash.slice(1);
    let owner, stopped = false, received;
    let countdown;

    function displayFile(file) {
        el('filename').textContent = file.name;
        el('filesize').textContent = size(file.size);
        show('document');
    }

    function startClock() {
        const deadline = Date.now() + 900000;
        function tick() {
            const seconds = Math.max(0, Math.ceil((deadline - Date.now()) / 1000));
            const clock = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
            el('remaining').textContent = seconds ? 'Expire dans ' + clock : 'Lien expiré';
            el('copy').disabled = seconds === 0;
        }
        tick();
        countdown = setInterval(tick, 1000);
    }

    async function signal(op, data = {}) {
        const response = await fetch('/p2p', {
            method: 'POST', cache: 'no-store', redirect: 'error',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, Accept: 'application/json' },
            body: JSON.stringify({ op, ...data }), keepalive: op === 'close',
            signal: AbortSignal.timeout(10000)
        });
        if (!response.ok) {
            const message = {
                403: 'Accès refusé. Vérifiez votre session.',
                410: 'Ce lien a expiré ou a été fermé.',
                429: 'Limite de demandes atteinte. Utilisez un nouveau lien.'
            };
            throw new Error(message[response.status] || 'Service indisponible.');
        }
        return response.json();
    }

    function closeRoom() {
        clearInterval(countdown);
        if (owner) signal('close', owner).catch(() => {});
        owner = null;
        show('invite', false);
    }

    let cancelWrite;
    function stop(message) {
        cancelWrite?.();
        cancelWrite = null;
        stopped = true;
        el('accept').onclick = null;
        el('peers').replaceChildren();
        show('recipients', false);
        show('document', false);
        el('heading').textContent = 'Transfert direct';
        closeRoom();
        for (const pc of connections) pc.close();
        connections.clear();
        for (const id of ['accept', 'stop', 'progress', 'send', 'join']) show(id, false);
        show('again');
        status(message);
    }

    function connect(fail) {
        const pc = new RTCPeerConnection({ iceServers: stun ? [{ urls: stun }] : [] });
        connections.add(pc);
        let timer;
        const touch = () => {
            clearTimeout(timer);
            timer = setTimeout(() => abort('Délai dépassé. Vérifiez les deux réseaux.'), 60000);
        };
        function finish() {
            clearTimeout(timer);
            connections.delete(pc);
            pc.close();
        }
        function abort(message = 'Connexion interrompue.') {
            if (!stopped && connections.has(pc)) {
                finish();
                fail(message);
            }
        }
        pc.onconnectionstatechange = () => {
            if (pc.connectionState === 'failed') abort();
        };
        touch();
        return { pc, finish, touch, abort };
    }

    // Send a complete description so PHP never needs to relay individual ICE candidates.
    async function describe(pc) {
        await pc.setLocalDescription();
        for (let i = 0; i < 50 && pc.iceGatheringState !== 'complete'; i++) await sleep(100);
        return pc.localDescription.sdp;
    }

    async function serve(file, peer, offer, row) {
        const bar = row.parentElement.querySelector('progress');
        const report = (text, percent) => {
            if (row.textContent === text) return;
            row.textContent = text;
            row.parentElement.classList.toggle('done', text === 'Fichier reçu');
            bar.hidden = percent === undefined;
            if (!bar.hidden) bar.value = percent;
        };
        const { pc, finish, touch, abort } = connect(report);
        let channel;
        try {
            pc.ondatachannel = event => {
                const dc = event.channel;
                if (channel || dc.label !== 'file') return dc.close();
                channel = dc;
                dc.onclose = () => abort();
                dc.onerror = () => abort();
                let state = 'waiting';
                dc.onopen = () => {
                    report('En attente d’acceptation');
                    dc.send(JSON.stringify({ name: file.name, size: file.size }));
                };
                dc.onmessage = async ({ data }) => {
                    if (state === 'sent' && data === 'ok') {
                        report('Fichier reçu');
                        finish();
                        return;
                    }
                    if (state !== 'waiting' || data !== 'accept') return abort();
                    state = 'sending';
                    try {
                        for (let offset = 0; offset < file.size; offset += 16384) {
                            while (dc.bufferedAmount > 524288 && dc.readyState === 'open') await sleep(20);
                            if (dc.readyState !== 'open') return abort();
                            const block = await file.slice(offset, offset + 16384).arrayBuffer();
                            dc.send(block);
                            touch();
                            const percent = Math.floor(100 * (offset + block.byteLength) / file.size);
                            report('Envoi · ' + percent + ' %', percent);
                        }
                        state = 'sent';
                        dc.send('end');
                    } catch { abort(); }
                };
            };
            await pc.setRemoteDescription({ type: 'offer', sdp: offer });
            await signal('answer', { ...owner, peer, sdp: await describe(pc) });
        } catch { abort('Connexion impossible.'); }
    }

    async function publish(file) {
        if (!file || !file.size) return status('Choisissez un fichier non vide.');
        show('send', false);
        show('relay', false);
        show('again', false);
        show('stop');
        displayFile(file);
        el('heading').textContent = 'Partage en cours';
        status('Création du lien…');
        const seen = new Set();
        try {
            owner = await signal('create');
            if (stopped) return closeRoom();
            el('url').value = location.origin + '/p2p#' + owner.room;
            show('invite');
            status('');
            startClock();
            show('recipients');
            while (!stopped) {
                const { offers } = await signal('listen', owner);
                if (stopped) return;
                for (const [peer, { offer }] of Object.entries(offers)) {
                    if (seen.has(peer)) continue;
                    seen.add(peer);
                    const row = document.createElement('span');
                    show('waiting', false);
                    el('count').textContent = seen.size + ' / 4';
                    const line = document.createElement('div');
                    line.className = 'direct-peer';
                    const bar = document.createElement('progress');
                    bar.max = 100;
                    bar.hidden = true;
                    bar.setAttribute('aria-label', 'Envoi au destinataire ' + seen.size);
                    line.append('Destinataire ' + seen.size, row, bar);
                    row.textContent = 'Connexion…';
                    el('peers').append(line);
                    serve(file, peer, offer, row).catch(() => { row.textContent = 'WebRTC indisponible.'; });
                }
                await sleep(2000);
            }
        } catch (error) {
            if (stopped) return;
            closeRoom();
            show('waiting', false);
            show('recipients', seen.size > 0);
            el('heading').textContent = 'Lien indisponible';
            show('again');
            status(error.message + (connections.size ? ' Les transferts connectés continuent.' : ''));
        }
    }

    async function join() {
        show('join', false);
        show('stop');
        status('Connexion à l’expéditeur…');
        let writer, writes = Promise.resolve(), pending = 0;
        const { pc, touch, abort, finish } = connect(stop);
        cancelWrite = () => { if (writer) writer.abort().catch(() => {}); };
        const dc = pc.createDataChannel('file');
        dc.binaryType = 'arraybuffer';
        let meta, accepted = false, bytes = 0;
        const blocks = [];
        dc.onclose = () => abort();
        dc.onerror = () => abort();
        dc.onmessage = async ({ data }) => {
            try {
                touch();
                if (!meta) {
                    if (typeof data !== 'string' || data.length > 2048) return abort();
                    meta = JSON.parse(data);
                    if (typeof meta.name !== 'string' || !Number.isSafeInteger(meta.size)
                        || meta.size <= 0) return abort('Fichier non valide.');
                    meta.name = meta.name.replace(/[\\/\x00-\x1f\u202a-\u202e\u2066-\u2069]/g, '_').slice(0, 255) || 'fichier';
                    displayFile(meta);
                    status('Acceptez uniquement un fichier attendu.');
                    show('accept');
                    if (meta.size > limit && !window.showSaveFilePicker)
                        return abort('Pour recevoir plus de 256 Mio, utilisez CloudDrop pour Windows ou un navigateur avec écriture directe sur disque.');
                    el('accept').onclick = async () => {
                        if (meta.size > limit) {
                            try {
                                el('accept').disabled = true;
                                const handle = await window.showSaveFilePicker({ suggestedName: 'reception.bin' });
                                writer = await handle.createWritable();
                                if (stopped || dc.readyState !== 'open') return await writer.abort();
                            } catch { return abort('Enregistrement annulé ou impossible.'); }
                        }
                        show('accept', false);
                        show('progress');
                        el('progress').max = meta.size;
                        accepted = true;
                        touch();
                        dc.send('accept');
                    };
                } else if (!accepted) {
                    abort();
                } else if (data instanceof ArrayBuffer) {
                    if (data.byteLength !== Math.min(16384, meta.size - bytes) || !data.byteLength) return abort();
                    if (writer) {
                        pending += data.byteLength;
                        if (pending > 32 * 1024 * 1024) return abort('Écriture trop lente sur le disque.');
                        writes = writes.then(() => writer.write(data))
                            .then(() => { pending -= data.byteLength; })
                            .catch(() => abort('Écriture impossible.'));
                    } else blocks.push(data);
                    bytes += data.byteLength;
                    el('progress').value = bytes;
                    status('Réception · ' + size(bytes) + ' sur ' + size(meta.size));
                } else if (data === 'end' && bytes === meta.size) {
                    dc.onmessage = null;
                    if (writer) {
                        await writes;
                        if (stopped) return;
                        await writer.close();
                        writer = null;
                    } else {
                        received = new File(blocks, meta.name, { type: 'application/octet-stream' });
                        blocks.length = 0;
                        el('save').href = URL.createObjectURL(received);
                        el('save').download = received.name;
                    }
                    cancelWrite = null;
                    dc.onclose = finish;
                    dc.onerror = finish;
                    dc.send('ok');
                    connections.delete(pc);
                    setTimeout(finish, 2000);
                    el('accept').onclick = null;
                    el('heading').textContent = 'Fichier reçu';
                    status(received ? 'Le fichier est prêt à être enregistré.' : 'Fichier enregistré sur le disque.');
                    show('progress', false);
                    show('stop', false);
                    show('save', !!received);
                    show('relay', !!received && member === '1');
                    show('again');
                } else abort('Transfert incomplet.');
            } catch { abort('Fichier non valide.'); }
        };
        try {
            const sdp = await describe(pc);
            if (stopped) return;
            const { ticket } = await signal('join', { room, sdp });
            while (!stopped) {
                await sleep(1500);
                const { answer } = await signal('poll', { room, ticket });
                if (answer) return await pc.setRemoteDescription({ type: 'answer', sdp: answer });
            }
        } catch (error) { abort(error.message); }
    }

    const picker = el('file');
    picker.onchange = () => {
        const file = picker.files[0];
        const valid = file && file.size > 0;
        el('create').disabled = !valid;
        el('pick').textContent = file ? file.name : 'Déposez un fichier ici';
        el('browse').firstChild.textContent = file ? size(file.size) + ' · ' : 'ou ';
        el('browse').querySelector('b').textContent = file ? 'Changer de fichier' : 'parcourez vos fichiers';
        status(file && !valid ? 'Choisissez un fichier non vide.' : '');
    };
    picker.ondragover = () => el('drop').classList.add('dragging');
    picker.ondragleave = picker.ondrop = () => el('drop').classList.remove('dragging');
    el('create').onclick = () => publish(picker.files[0]);
    el('relay').onclick = () => {
        history.replaceState(null, '', '/p2p');
        publish(received);
    };
    el('join').onclick = () => join().catch(() => stop('Connexion impossible.'));
    el('stop').onclick = () => stop('Transfert arrêté.');
    el('copy').onclick = async () => {
        try {
            await navigator.clipboard.writeText(el('url').value);
            el('copy').querySelector('span').textContent = 'Copié';
            setTimeout(() => { el('copy').querySelector('span').textContent = 'Copier'; }, 2200);
        } catch {
            el('url').select();
            status('Copiez le lien sélectionné pour le partager.');
        }
    };
    addEventListener('pagehide', () => stop('Transfert fermé.'));
    if (!isSecureContext || !window.RTCPeerConnection || !AbortSignal.timeout) {
        status('Utilisez un navigateur récent compatible WebRTC en HTTPS.');
    } else if (/^[a-f0-9]{64}$/.test(room)) {
        el('heading').textContent = 'Réception de fichier';
        status('Rejoignez le transfert pour voir le nom et la taille du fichier avant de l’accepter.');
        show('join');
    } else if (room) {
        status('Lien incomplet ou invalide.');
    } else {
        show(member === '1' ? 'send' : 'login');
    }
})();
