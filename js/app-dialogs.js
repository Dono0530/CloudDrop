(() => {
    const queue = [];
    let active = null;
    let resolveActive = null;
    let restoreFocus = null;
    let dialog;
    let title;
    let message;
    let inputSlot;
    let cancelButton;
    let confirmButton;
    let dialogInput = null;

    function ensureDialog() {
        if (dialog) return;
        dialog = document.createElement('dialog');
        dialog.className = 'app-dialog';
        dialog.setAttribute('aria-labelledby', 'appDialogTitle');
        dialog.setAttribute('aria-describedby', 'appDialogMessage');
        dialog.innerHTML = `
            <section class="app-dialog-panel">
                <header class="app-dialog-heading">
                    <span class="app-dialog-icon" aria-hidden="true"><i></i></span>
                    <div><span class="app-dialog-eyebrow">CloudDrop</span><h2 id="appDialogTitle"></h2></div>
                </header>
                <p id="appDialogMessage" class="app-dialog-message"></p>
                <div class="app-dialog-input-slot"></div>
                <footer class="app-dialog-actions">
                    <button type="button" class="btn-modern btn-outline-modern app-dialog-cancel"></button>
                    <button type="button" class="btn-modern btn-primary-modern app-dialog-confirm"></button>
                </footer>
            </section>`;
        document.body.append(dialog);
        title = dialog.querySelector('#appDialogTitle');
        message = dialog.querySelector('#appDialogMessage');
        inputSlot = dialog.querySelector('.app-dialog-input-slot');
        cancelButton = dialog.querySelector('.app-dialog-cancel');
        confirmButton = dialog.querySelector('.app-dialog-confirm');

        cancelButton.addEventListener('click', () => finish(active?.mode === 'prompt' ? null : false));
        confirmButton.addEventListener('click', async () => {
            if (confirmButton.dataset.closeAfterCopyFailure === '1') {
                finish(false);
                return;
            }
            if (active?.mode === 'copy') {
                try {
                    await navigator.clipboard.writeText(active.value);
                    finish(true);
                } catch {
                    message.textContent = 'La copie automatique est bloquée. Le lien est sélectionné : copiez-le avec Ctrl+C ou ⌘C.';
                    dialogInput?.focus();
                    dialogInput?.select();
                    confirmButton.textContent = 'Fermer';
                    confirmButton.dataset.closeAfterCopyFailure = '1';
                }
                return;
            }
            finish(active?.mode === 'prompt' ? dialogInput?.value ?? '' : true);
        });
        dialog.addEventListener('cancel', event => {
            event.preventDefault();
            finish(active?.mode === 'prompt' ? null : false);
        });
    }

    function finish(value) {
        if (!resolveActive) return;
        const resolve = resolveActive;
        resolveActive = null;
        active = null;
        dialogInput = null;
        confirmButton?.removeAttribute('data-close-after-copy-failure');
        if (dialog?.open) dialog.close();
        resolve(value);
        const focusTarget = restoreFocus;
        restoreFocus = null;
        window.setTimeout(() => {
            if (focusTarget instanceof HTMLElement && focusTarget.isConnected) focusTarget.focus();
            startNext();
        }, 0);
    }

    function startNext() {
        if (resolveActive || queue.length === 0) return;
        ensureDialog();
        active = queue.shift();
        restoreFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        resolveActive = active.resolve;
        title.textContent = active.title || (active.mode === 'confirm' ? 'Confirmer l’action' : active.mode === 'copy' ? 'Copier le lien' : 'Message');
        message.textContent = active.message;
        inputSlot.replaceChildren();
        dialog.classList.toggle('is-danger', active.tone === 'danger');
        dialog.querySelector('.app-dialog-icon i').className = active.icon || (active.mode === 'confirm' ? 'bi bi-question-circle' : active.mode === 'copy' ? 'bi bi-clipboard' : 'bi bi-info-circle');

        cancelButton.hidden = active.mode === 'alert';
        cancelButton.textContent = active.cancelText || 'Annuler';
        confirmButton.textContent = active.confirmText || (active.mode === 'alert' ? 'Compris' : active.mode === 'copy' ? 'Copier' : 'Confirmer');

        if (active.mode === 'prompt' || active.mode === 'copy') {
            dialogInput = document.createElement('input');
            dialogInput.type = active.mode === 'copy' ? 'text' : 'text';
            dialogInput.className = 'form-control-modern app-dialog-input';
            dialogInput.value = active.value || '';
            if (active.mode === 'copy') dialogInput.readOnly = true;
            dialogInput.setAttribute('aria-label', active.mode === 'copy' ? 'Lien à copier' : active.inputLabel || 'Votre réponse');
            inputSlot.append(dialogInput);
        }

        dialog.showModal();
        window.requestAnimationFrame(() => {
            if (dialogInput) {
                dialogInput.focus();
                if (active?.mode === 'copy') dialogInput.select();
            } else confirmButton.focus();
        });
    }

    function show(options) {
        return new Promise(resolve => {
            queue.push({ ...options, resolve });
            startNext();
        });
    }

    const dialogs = {
        alert: (messageText, options = {}) => show({ mode: 'alert', message: String(messageText), ...options }),
        confirm: (messageText, options = {}) => show({ mode: 'confirm', message: String(messageText), ...options }),
        prompt: (messageText, value = '', options = {}) => show({ mode: 'prompt', message: String(messageText), value: String(value), ...options }),
        showCopy: value => show({ mode: 'copy', message: 'Sélectionnez le lien, puis copiez-le ou utilisez le bouton ci-dessous.', value: String(value) }),
    };

    window.CloudDropDialogs = dialogs;
    window.alert = messageText => { void dialogs.alert(messageText); };

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.dataset.confirm) return;
        if (form.dataset.appConfirmProceed === '1') {
            delete form.dataset.appConfirmProceed;
            return;
        }
        event.preventDefault();
        const submitter = event.submitter;
        void dialogs.confirm(form.dataset.confirm, {
            title: form.dataset.confirmTitle || 'Confirmer l’action',
            tone: form.dataset.confirmTone || 'default',
            confirmText: form.dataset.confirmButton || 'Confirmer',
        }).then(confirmed => {
            if (!confirmed || !form.isConnected) return;
            form.dataset.appConfirmProceed = '1';
            if (typeof form.requestSubmit === 'function') form.requestSubmit(submitter || undefined);
            else form.submit();
        });
    }, true);
})();
