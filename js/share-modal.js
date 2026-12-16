(() => {
    const modal = document.getElementById('shareModal');
    const form = modal.querySelector('form');
    const submit = form.querySelector('#shareBtn');
    const warning = form.querySelector('#shareRiskWarning');
    const expiry = form.elements.custom_expiry_at;
    const link = form.querySelector('#shareLink');
    const result = form.querySelector('#shareResult');
    let selection;

    function localDateTime(date) {
        const pad = value => String(value).padStart(2, '0');
        return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
    }

    function openShare(button) {
        form.reset();
        selection = { elevated: button.dataset.fileRisk === 'elevated' };
        form.elements.file_id.value = button.dataset.fileId;
        form.querySelector('#shareFileName').textContent = button.dataset.fileName;
        warning.hidden = !selection.elevated;
        result.hidden = true;
        submit.disabled = false;
        const minimum = new Date();
        minimum.setMinutes(minimum.getMinutes() + 6);
        const maximum = new Date();
        maximum.setFullYear(maximum.getFullYear() + 1);
        expiry.min = localDateTime(minimum);
        expiry.max = localDateTime(maximum);
        form.querySelector('[data-expiry-mode="preset"]').click();
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }

    function shareUrl(path) {
        if (!path) return '';
        const url = new URL(path, location.origin);
        return url.origin === location.origin ? url.href : '';
    }

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (!selection || submit.disabled) return;
        // A response for a previous file must never replace the current link.
        const current = selection;
        submit.disabled = true;
        try {
            if (current.elevated) {
                const confirmed = await window.CloudDropDialogs.confirm(
                    'CloudDrop ne vérifie pas les fichiers avec un antivirus. Vérifiez le contenu et vos droits de diffusion avant de continuer.',
                    { title: 'Confirmer le partage', tone: 'danger', confirmText: 'Créer le lien' }
                );
                if (!confirmed || selection !== current) return;
            }
            const response = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form) });
            const data = await response.json();
            if (selection !== current) return;
            if (!response.ok || !data.success) {
                showToast(data.error || 'Impossible de créer le lien.', 'error');
                return;
            }
            const url = shareUrl(data.url);
            if (!url) {
                showToast('Le lien créé est invalide. Réessayez.', 'error');
                return;
            }
            link.value = url;
            result.hidden = false;
            showToast('Lien de partage créé', 'success');
        } catch {
            if (selection === current) showToast('Impossible de créer le lien. Réessayez.', 'error');
        } finally {
            if (selection === current) submit.disabled = false;
        }
    });

    modal.addEventListener('hidden.bs.modal', () => {
        selection = null;
        form.reset();
    });

    form.querySelector('[data-copy-share-link]').addEventListener('click', async () => {
        link.select();
        try {
            await navigator.clipboard.writeText(link.value);
            showToast('Lien copié !', 'success');
        } catch {
            showToast('Copie automatique indisponible. Copiez le lien sélectionné.', 'error');
        }
    });

    document.querySelectorAll('[data-share-file]').forEach(button => {
        button.addEventListener('click', () => openShare(button));
    });
})();
