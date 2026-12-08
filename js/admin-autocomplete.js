document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('adminTargetPseudo');
    const list = document.getElementById('adminCandidateSuggestions');
    const source = document.getElementById('adminCandidateList');
    if (!(input instanceof HTMLInputElement) || !(list instanceof HTMLElement) || !(source instanceof HTMLDataListElement)) return;

    const candidates = Array.from(source.options, option => option.value).filter(Boolean);
    let matches = [];
    let activeIndex = -1;

    function close() {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    }

    function choose(index) {
        const candidate = matches[index];
        if (!candidate) return;
        input.value = candidate;
        input.dispatchEvent(new Event('change', { bubbles: true }));
        close();
        input.focus();
    }

    function setActive(index) {
        if (!matches.length) return;
        activeIndex = (index + matches.length) % matches.length;
        Array.from(list.children).forEach((option, optionIndex) => {
            const active = optionIndex === activeIndex;
            option.classList.toggle('is-active', active);
            option.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        input.setAttribute('aria-activedescendant', 'adminCandidateOption' + activeIndex);
        list.children[activeIndex]?.scrollIntoView({ block: 'nearest' });
    }

    function render() {
        const query = input.value.trim().toLocaleLowerCase('fr');
        matches = candidates.filter(candidate => candidate.toLocaleLowerCase('fr').includes(query)).slice(0, 8);
        list.replaceChildren();
        if (!matches.length) {
            close();
            return;
        }

        matches.forEach((candidate, index) => {
            const option = document.createElement('button');
            option.type = 'button';
            option.id = 'adminCandidateOption' + index;
            option.className = 'admin-autocomplete-option';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.textContent = candidate;
            option.addEventListener('pointerdown', event => event.preventDefault());
            option.addEventListener('click', () => choose(index));
            list.append(option);
        });
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    input.addEventListener('input', render);
    input.addEventListener('focus', render);
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' && !list.hidden) {
            event.preventDefault();
            setActive(activeIndex + 1);
        } else if (event.key === 'ArrowUp' && !list.hidden) {
            event.preventDefault();
            setActive(activeIndex < 0 ? matches.length - 1 : activeIndex - 1);
        } else if (event.key === 'Enter' && !list.hidden && activeIndex >= 0) {
            event.preventDefault();
            choose(activeIndex);
        } else if (event.key === 'Escape') {
            close();
        }
    });
    document.addEventListener('pointerdown', event => {
        if (!event.target.closest('.admin-autocomplete-control')) close();
    });
    input.form?.addEventListener('submit', close);
});
