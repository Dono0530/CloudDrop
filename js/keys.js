document.querySelectorAll('[data-copy]').forEach(button => {
    const original = button.innerHTML;
    let timer;
    button.setAttribute('aria-live', 'polite');
    button.addEventListener('click', async () => {
        const source = document.getElementById(button.dataset.copy);
        try {
            await navigator.clipboard.writeText(source.value ?? source.textContent);
            button.textContent = 'Copié !';
        } catch {
            if (source.select) source.select();
            else window.getSelection().selectAllChildren(source);
            button.textContent = 'Copiez la sélection';
        }
        clearTimeout(timer);
        timer = setTimeout(() => { button.innerHTML = original; }, 2500);
    });
});
document.querySelectorAll('[data-revoke]').forEach(form => {
    form.addEventListener('submit', event => {
        const name = form.closest('article').querySelector('h3').textContent;
        if (!confirm('Révoquer la clé « ' + name + ' » ? Cette application perdra immédiatement son accès.')) {
            event.preventDefault();
        }
    });
});
