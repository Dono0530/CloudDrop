// Le champ d’origine conserve le format local attendu par PHP.
function mountExpiryCalendar(input, panel) {
    const pad = n => String(n).padStart(2, '0');
    const key = d => [d.getFullYear(), pad(d.getMonth() + 1), pad(d.getDate())].join('-');
    const monthName = new Intl.DateTimeFormat('fr-FR', {month:'long', year:'numeric'});
    const fullDate = new Intl.DateTimeFormat('fr-FR', {dateStyle:'full'});
    const box = document.createElement('div');
    box.className = 'expiry-calendar';
    box.innerHTML = `
        <div class="date-nav">
            <button type="button" aria-label="Mois précédent"><i class="bi bi-chevron-left"></i></button>
            <strong aria-live="polite"></strong>
            <button type="button" aria-label="Mois suivant"><i class="bi bi-chevron-right"></i></button>
        </div>
        <div class="date-week" aria-hidden="true"><span>Lu</span><span>Ma</span><span>Me</span><span>Je</span><span>Ve</span><span>Sa</span><span>Di</span></div>
        <div class="date-grid" role="group" aria-label="Jour d’expiration"></div>
        <div class="date-clock">
            <span></span>
            <input aria-label="Heures" type="number" min="0" max="23" required inputmode="numeric">
            <b>:</b>
            <input aria-label="Minutes" type="number" min="0" max="59" required inputmode="numeric">
        </div>
        <small role="status"></small>`;
    panel.append(box);
    (input.closest('.share-expiry-date-field') || input).hidden = true;
    const [prev,next] = box.querySelectorAll('button');
    const [hour,minute] = box.querySelectorAll('input');
    const grid = box.querySelector('.date-grid');
    const message = box.querySelector('small');
    let month, day;
    function sync() {
        hour.setCustomValidity('');
        const value = day + 'T' + pad(hour.value) + ':' + pad(minute.value);
        const invalid = !hour.validity.valid || !minute.validity.valid;
        const outside = value < input.min || value > input.max;
        const problem = invalid ? 'Indiquez une heure valide.' : outside
            ? 'Choisissez une heure entre ' + input.min.replace('T',' à ') + ' et ' + input.max.replace('T',' à ') + '.' : '';
        message.textContent = problem;
        message.hidden = !problem;
        if (!invalid) hour.setCustomValidity(problem);
        input.value = problem ? '' : value;
        box.querySelector('.date-clock span').textContent = new Date(day + 'T12:00').toLocaleDateString('fr-FR',{day:'numeric', month:'short',year:'numeric'});
    }
    function render() {
        const year = month.getFullYear(), m = month.getMonth();
        const length = new Date(year,m+1,0).getDate();
        box.querySelector('strong').textContent = monthName.format(month);
        prev.disabled = key(new Date(year,m,0)) < input.min.slice(0,10);
        next.disabled = key(new Date(year,m+1,1)) > input.max.slice(0,10);
        grid.replaceChildren();
        for (let d=1; d<=length; d++) {
            const date = new Date(year,m,d);
            const iso = key(date);
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = d;
            if (d === 1) button.style.gridColumnStart = (date.getDay()+6)%7+1;
            button.disabled = iso < input.min.slice(0,10) || iso > input.max.slice(0,10);
            button.setAttribute('aria-label',fullDate.format(date));
            button.setAttribute('aria-pressed',String(day === iso));
            if (iso === key(new Date())) button.setAttribute('aria-current','date');
            button.addEventListener('click', () => {
                day = iso;
                grid.querySelector('[aria-pressed=true]')?.setAttribute('aria-pressed','false');
                button.setAttribute('aria-pressed','true');
                sync();
            });
            grid.append(button);
        }
    }
    prev.addEventListener('click', () => { month.setMonth(month.getMonth()-1); render(); });
    next.addEventListener('click', () => { month.setMonth(month.getMonth()+1); render(); });
    for (const field of [hour,minute]) {
        field.addEventListener('input',sync);
        field.addEventListener('blur',()=>{ if (field.value) field.value = pad(field.value); });
    }
    return enabled => {
        hour.disabled = minute.disabled = !enabled;
        if (!enabled) return;
        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate()+1);
        let value = input.value || key(tomorrow) + 'T12:00';
        if (value < input.min) value = input.min;
        if (value > input.max) value = input.max;
        day = value.slice(0,10);
        month = new Date(day.slice(0,7) + '-01T12:00');
        hour.value = value.slice(11,13);
        minute.value = value.slice(14,16);
        render();
        sync();
    };
}

/* Sélecteur partagé : une durée suggérée ou une date d'expiration précise. */
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-share-expiry-picker]').forEach(function (picker) {
        var presetPanel = picker.querySelector('[data-expiry-panel="preset"]');
        var customPanel = picker.querySelector('[data-expiry-panel="custom"]');
        var presetInputs = presetPanel ? presetPanel.querySelectorAll('select, input[type=radio]') : [];
        var customInput = customPanel ? customPanel.querySelector('input[type="datetime-local"]') : null;
        var buttons = picker.querySelectorAll('[data-expiry-mode]');
        if (!presetPanel || !customPanel || !presetInputs.length || !customInput || !buttons.length) return;

        const calendar = mountExpiryCalendar(customInput, customPanel);
        function setMode(mode) {
            var custom = mode === 'custom';
            presetPanel.hidden = custom;
            customPanel.hidden = !custom;
            presetInputs.forEach(function (presetInput) { presetInput.disabled = custom; });
            customInput.disabled = !custom;
            calendar(custom);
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
