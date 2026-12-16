/* Sélecteur partagé : une durée suggérée ou une date d'expiration précise. */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-share-expiry-picker]').forEach(function (picker) {
        var presetPanel = picker.querySelector('[data-expiry-panel="preset"]');
        var customPanel = picker.querySelector('[data-expiry-panel="custom"]');
        var presetInputs = presetPanel ? presetPanel.querySelectorAll('select, input[type=radio]') : [];
        var customInput = customPanel ? customPanel.querySelector('input[type="datetime-local"]') : null;
        var buttons = picker.querySelectorAll('[data-expiry-mode]');
        if (!presetPanel || !customPanel || !presetInputs.length || !customInput || !buttons.length) return;

        function setMode(mode) {
            var custom = mode === 'custom';
            presetPanel.hidden = custom;
            customPanel.hidden = !custom;
            presetInputs.forEach(function (presetInput) { presetInput.disabled = custom; });
            customInput.disabled = !custom;
            buttons.forEach(function (button) {
                var active = button.dataset.expiryMode === mode;
                button.classList.toggle('is-active', active);
                button.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        }

        buttons.forEach(function (button) {
            button.addEventListener('click', function () { setMode(button.dataset.expiryMode || 'preset'); });
        });
        setMode('preset');
    });
});
