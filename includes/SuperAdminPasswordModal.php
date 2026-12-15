<?php
/** Fenêtre partagée de confirmation des actions réservées au super-administrateur. */
?>
<div class="modal fade modal-modern" id="superAdminPasswordModal" tabindex="-1" aria-labelledby="superAdminPasswordTitle" aria-describedby="superAdminPasswordMessage" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="superAdminPasswordTitle"><i class="bi bi-shield-lock" aria-hidden="true"></i> Confirmation requise</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <form id="superAdminPasswordPrompt" novalidate>
                <div class="modal-body">
                    <p id="superAdminPasswordMessage" class="mb-3">Saisissez votre mot de passe super-admin pour continuer.</p>
                    <label class="form-label" for="superAdminPasswordInput">Mot de passe super-admin</label>
                    <input id="superAdminPasswordInput" type="password" class="form-control-modern" autocomplete="current-password" required>
                    <div class="invalid-feedback">Le mot de passe est obligatoire.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-modern btn-outline-modern" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn-modern btn-primary-modern"><i class="bi bi-shield-check"></i> Confirmer</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script<?= Ui::cspNonceAttribute() ?>>
document.addEventListener('DOMContentLoaded', function () {
    var modalElement = document.getElementById('superAdminPasswordModal');
    var promptForm = document.getElementById('superAdminPasswordPrompt');
    var passwordInput = document.getElementById('superAdminPasswordInput');
    var title = document.getElementById('superAdminPasswordTitle');
    var message = document.getElementById('superAdminPasswordMessage');
    var pendingForm = null;
    if (!modalElement || !promptForm || !passwordInput || !window.bootstrap) return;
    var modal = bootstrap.Modal.getOrCreateInstance(modalElement);

    document.querySelectorAll('form[data-superadmin-password]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.superadminApproved === '1') {
                delete form.dataset.superadminApproved;
                return;
            }
            event.preventDefault();
            pendingForm = form;
            title.innerHTML = '<i class="bi bi-shield-lock" aria-hidden="true"></i> ' + (form.dataset.superadminTitle || 'Confirmation requise');
            message.textContent = form.dataset.superadminMessage || 'Saisissez votre mot de passe super-admin pour continuer.';
            passwordInput.value = '';
            passwordInput.classList.remove('is-invalid');
            modal.show();
        });
    });

    modalElement.addEventListener('shown.bs.modal', function () { passwordInput.focus(); });
    modalElement.addEventListener('hidden.bs.modal', function () {
        passwordInput.value = '';
        passwordInput.classList.remove('is-invalid');
    });

    promptForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!pendingForm || passwordInput.value === '') {
            passwordInput.classList.add('is-invalid');
            passwordInput.focus();
            return;
        }
        var field = pendingForm.querySelector('input[name="current_password"]');
        if (!field) {
            field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'current_password';
            pendingForm.appendChild(field);
        }
        field.value = passwordInput.value;
        pendingForm.dataset.superadminApproved = '1';
        modal.hide();
        pendingForm.requestSubmit();
    });
});
</script>
