// Paths are local configuration. No submission to PHP or storage in the browser.
(() => {
    const pc = document.getElementById('sync-pc');
    if (!pc) return;
    const hint = document.getElementById('sync-hint');
    const download = document.getElementById('sync-export');
    const labels = [...document.querySelectorAll('#sync-config [data-devices]')];
    const visible = () => labels.filter(label => !label.hidden);
    function select() {
        for (const label of labels) {
            label.hidden = !label.dataset.devices.split(',').includes(pc.value);
            label.querySelector('input').value = '';
        }
        document.getElementById('sync-home').value = '';
        download.disabled = visible().length === 0;
        hint.textContent = download.disabled ? 'Ajoutez cet appareil à un groupe.' : '';
    }
    pc.addEventListener('change', select);
    select();
    download.addEventListener('click', () => {
        const home = document.getElementById('sync-home').value.trim().replace(/[\\/]+$/, '');
        const folders = visible().map(label => {
            const input = label.querySelector('input');
            return { group_id: Number(input.dataset.group), root: input.value.trim() };
        });
        if (![home, ...folders.map(f => f.root)].every(path => /^(?:[a-z]:[\\/]|\/).+/i.test(path))) {
            hint.textContent = 'Saisissez un chemin absolu pour chaque dossier.';
            return;
        }
        const separator = home.startsWith('/') ? '/' : '\\';
        const config = {
            server: location.origin,
            token_file: home + separator + 'device.key',
            state_dir: home + separator + 'state',
            folders
        };
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([JSON.stringify(config, null, 2)], { type: 'application/json' }));
        a.download = 'config.json';
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 5000);
        hint.textContent = 'Configuration générée sans la clé de l’appareil.';
    });
})();
