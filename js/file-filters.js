/* Listes de filtre accessibles : le select natif reste disponible sans JavaScript. */
document.addEventListener('DOMContentLoaded', () => {
    const enhanced = [];

    function closeAll(except = null) {
        enhanced.forEach(control => {
            if (control !== except) control.close();
        });
    }

    document.querySelectorAll('.file-filter-select > select.form-control-modern').forEach(select => {
        const shell = select.parentElement;
        if (!shell || !select.id) return;

        const options = Array.from(select.options);
        const selectedIndex = () => Math.max(0, select.selectedIndex);
        const button = document.createElement('button');
        const menu = document.createElement('div');
        const optionButtons = [];
        const label = Array.from(document.querySelectorAll('label')).find(item => item.htmlFor === select.id);

        button.type = 'button';
        button.id = select.id + 'Button';
        button.className = 'file-filter-select-button';
        button.setAttribute('aria-haspopup', 'listbox');
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-controls', select.id + 'Menu');
        if (label) {
            label.id = label.id || select.id + 'Label';
            label.htmlFor = button.id;
            button.setAttribute('aria-labelledby', label.id);
        } else {
            button.setAttribute('aria-label', select.getAttribute('aria-label') || 'Choisir une option');
        }

        menu.id = select.id + 'Menu';
        menu.className = 'file-filter-select-menu';
        menu.setAttribute('role', 'listbox');
        menu.hidden = true;

        function renderButton() {
            const option = options[selectedIndex()];
            button.replaceChildren();
            const text = document.createElement('span');
            text.className = 'file-filter-select-value';
            text.textContent = option ? option.textContent.trim() : '';
            const chevron = document.createElement('i');
            chevron.className = 'bi bi-chevron-down file-filter-select-chevron';
            chevron.setAttribute('aria-hidden', 'true');
            button.append(text, chevron);
            optionButtons.forEach((optionButton, index) => {
                const selected = index === selectedIndex();
                optionButton.classList.toggle('is-selected', selected);
                optionButton.setAttribute('aria-selected', selected ? 'true' : 'false');
            });
        }

        function choose(index) {
            const option = options[index];
            if (!option || option.disabled) return;
            select.selectedIndex = index;
            select.dispatchEvent(new Event('change', { bubbles: true }));
            renderButton();
            close();
            button.focus();
        }

        function moveActive(direction) {
            let index = selectedIndex();
            for (let attempts = 0; attempts < options.length; attempts++) {
                index = (index + direction + options.length) % options.length;
                if (!options[index].disabled) break;
            }
            optionButtons[index]?.focus();
        }

        function open() {
            closeAll(control);
            menu.hidden = false;
            button.setAttribute('aria-expanded', 'true');
        }

        function close() {
            menu.hidden = true;
            button.setAttribute('aria-expanded', 'false');
        }

        options.forEach((option, index) => {
            const optionButton = document.createElement('button');
            optionButton.type = 'button';
            optionButton.className = 'file-filter-select-option';
            optionButton.setAttribute('role', 'option');
            optionButton.disabled = option.disabled;
            optionButton.textContent = option.textContent.trim();
            optionButton.addEventListener('click', () => choose(index));
            optionButtons.push(optionButton);
            menu.append(optionButton);
        });

        const control = { close };
        button.addEventListener('click', () => menu.hidden ? open() : close());
        button.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                open();
                moveActive(event.key === 'ArrowDown' ? 1 : -1);
            } else if (event.key === 'Home' || event.key === 'End') {
                event.preventDefault();
                open();
                const index = event.key === 'Home' ? 0 : options.length - 1;
                optionButtons[index]?.focus();
            } else if (event.key === 'Escape') {
                close();
            }
        });
        menu.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const current = optionButtons.indexOf(document.activeElement);
                const from = current >= 0 ? current : selectedIndex();
                let index = from;
                for (let attempts = 0; attempts < options.length; attempts++) {
                    index = (index + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length;
                    if (!options[index].disabled) break;
                }
                optionButtons[index]?.focus();
            } else if (event.key === 'Escape' || event.key === 'Tab') {
                close();
                if (event.key === 'Escape') {
                    event.preventDefault();
                    button.focus();
                }
            }
        });
        select.addEventListener('change', renderButton);

        shell.classList.add('is-enhanced');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        shell.append(button, menu);
        renderButton();
        enhanced.push(control);
    });

    document.addEventListener('click', event => {
        if (!(event.target instanceof Element) || !event.target.closest('.file-filter-select')) closeAll();
    });
});
