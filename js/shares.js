(() => {
    const tools = document.querySelector('.hub-tools');
    if (!tools) return;
    const search = document.getElementById('shareQuery');
    const filter = document.getElementById('shareFilter');
    const clear = document.getElementById('clearShares');
    const result = document.querySelector('.hub-results');
    const normalize = value => value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
    const rows = [...document.querySelectorAll('[data-share-row]')].map(row => ({
        row, name: normalize(row.querySelector('[data-search-name]').innerText)
    }));
    tools.hidden = false;
    function refresh() {
        const query = normalize(search.value);
        let count = 0;
        for (const {row, name} of rows) {
            if (['active', 'limited'].includes(row.dataset.status) && Number(row.dataset.end) <= Date.now() / 1000) {
                row.dataset.status = 'expired';
                row.querySelector('.hub-state').textContent = 'Expiré';
                row.querySelector('[data-copy-share-token]')?.remove();
                const date = row.querySelector('.hub-state + span');
                date.textContent = date.textContent.replace('Expire le', 'Expiré le');
            }
            const remaining = row.querySelector('[data-remaining]');
            if (remaining) {
                const minutes = Math.ceil((Number(row.dataset.end) - Date.now() / 1000) / 60);
                const days = Math.floor(minutes / 1440);
                const hours = Math.floor(minutes / 60) % 24;
                remaining.textContent = minutes > 0
                    ? 'dans ' + (days ? days + ' j ' : '') + hours + ' h ' + minutes % 60 + ' min'
                    : 'dépassée';
            }
            row.hidden = !name.includes(query) || !!filter.value && filter.value !== row.dataset.status;
            if (!row.hidden) count++;
        }
        clear.hidden = result.hidden = !filter.value && !query;
        result.textContent = count ? count + (count === 1 ? ' résultat' : ' résultats') : 'Aucun partage trouvé';
    }
    search.addEventListener('input', refresh);
    filter.addEventListener('change', refresh);
    clear.addEventListener('click', () => {
        search.value = filter.value = '';
        refresh();
        search.focus();
    });
    refresh();
    if (document.querySelector('.hub-link')) setInterval(refresh, 15000);
    window.addEventListener('pageshow', refresh);
    document.querySelectorAll('[data-copy-share-token]').forEach(button => {
        button.addEventListener('click', async () => {
            const url = location.origin + '/php/share.php?token=' + encodeURIComponent(button.dataset.token);
            try {
                await navigator.clipboard.writeText(url);
                const label = button.querySelector('span');
                label.textContent = 'Copié !';
                setTimeout(() => { label.textContent = 'Copier le lien'; }, 1600);
            } catch {
                window.CloudDropDialogs?.showCopy(url);
            }
        });
    });
})();

document.querySelectorAll('.manage-remove input').forEach(checkbox => {
    const password = checkbox.form.querySelector('input[type="password"]');
    const sync = () => { password.disabled = checkbox.checked; };
    checkbox.addEventListener('change', sync);
    sync();
});
