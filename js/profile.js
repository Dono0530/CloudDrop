/* Aperçu local de photo et retour visuel sur la solidité du mot de passe. */
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.profile-security-action').forEach(section => {
        section.addEventListener('toggle', () => {
            if (section.open) return;
            const form = section.querySelector('form');
            form.reset();
            form.querySelectorAll('input[autocomplete$="password"]').forEach(input => { input.value = ''; });
            const meter = form.querySelector('[data-profile-password-strength]');
            if (meter) meter.hidden = true;
        });
    });

    const avatarInput = document.getElementById('profileAvatarInput');
    const avatarPreview = document.getElementById('profileAvatarPreview');
    const avatarFallback = document.getElementById('profileAvatarFallback');
    const avatarSubmit = document.getElementById('profileAvatarSubmit');
    const avatarStatus = document.getElementById('profileAvatarStatus');
    let previewUrl = null;

    avatarInput?.addEventListener('change', () => {
        const file = avatarInput.files?.[0];
        if (!file) return;
        const accepted = ['image/jpeg', 'image/png', 'image/webp'];
        if (!accepted.includes(file.type) || file.size > 2 * 1024 * 1024) {
            avatarSubmit.disabled = true;
            avatarStatus.textContent = 'Choisissez un JPEG, PNG ou WebP de 2 Mo maximum.';
            return;
        }
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = URL.createObjectURL(file);
        avatarPreview.src = previewUrl;
        avatarPreview.hidden = false;
        avatarFallback.hidden = true;
        avatarSubmit.disabled = false;
        avatarStatus.textContent = file.name + ' · prête à être enregistrée';
    });

    window.addEventListener('beforeunload', () => {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
    });

    document.querySelectorAll('form[data-oauth-submit]').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.dataset.submitting === '1') {
                event.preventDefault();
                return;
            }
            form.dataset.submitting = '1';
            const submitter = event.submitter instanceof HTMLButtonElement
                ? event.submitter
                : form.querySelector('button[type="submit"]');
            if (!submitter) return;
            submitter.textContent = form.dataset.submitLabel || 'Envoi en cours…';
            submitter.setAttribute('aria-busy', 'true');
        });
    });

    const password = document.getElementById('newPassword');
    const strength = document.querySelector('[data-profile-password-strength]');
    const strengthLabel = document.querySelector('[data-profile-password-label]');
    if (!password || !strength || !strengthLabel) return;

    password.addEventListener('input', () => {
        const value = password.value;
        strength.hidden = value.length === 0;
        if (!value) return;
        let score = 0;
        if (value.length >= 12) score++;
        if (value.length >= 16) score++;
        if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
        if (/\d/.test(value)) score++;
        if (/[^A-Za-z0-9]/.test(value)) score++;
        const level = Math.min(4, Math.max(1, score));
        const labels = ['Faible', 'Correct', 'Bon', 'Solide'];
        strength.dataset.level = String(level);
        strengthLabel.textContent = 'Mot de passe : ' + labels[level - 1];
    });
});
