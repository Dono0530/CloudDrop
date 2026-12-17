'use strict';

document.querySelectorAll('input[type="password"]').forEach(input => {
    const field = document.createElement('span');
    field.className = 'password-field';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'password-toggle';
    if (input.id) button.setAttribute('aria-controls', input.id);
    const icon = document.createElement('i');
    icon.setAttribute('aria-hidden', 'true');
    button.append(icon);
    input.before(field);
    field.append(input, button);

    function reveal(visible) {
        input.type = visible ? 'text' : 'password';
        button.title = visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe';
        button.setAttribute('aria-label', button.title);
        icon.className = visible ? 'bi bi-eye-slash' : 'bi bi-eye';
    }
    const hide = () => reveal(false);
    hide();
    button.addEventListener('click', () => reveal(input.type === 'password'));
    input.form?.addEventListener('reset', hide);
    input.closest('.modal')?.addEventListener('hidden.bs.modal', hide);
    window.addEventListener('pagehide', hide);
});
