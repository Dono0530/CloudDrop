// ═══════════════════════════════════════════════════════════════
// GESTION DU THÈME (Clair / Sombre)
// ═══════════════════════════════════════════════════════════════

function applyTheme(theme) {
    document.documentElement.setAttribute('data-theme', theme);
    updateThemeIcon(theme);
}

function syncTheme() {
    let saved;
    try { saved = localStorage.getItem('theme'); } catch {}
    applyTheme(['dark', 'light'].includes(saved) ? saved : systemTheme.matches ? 'dark' : 'light');
}

const systemTheme = window.matchMedia('(prefers-color-scheme: dark)');
systemTheme.addEventListener('change', syncTheme);
window.addEventListener('storage', event => {
    if (!event.key || event.key === 'theme') syncTheme();
});
syncTheme();

function toggleTheme() {
    const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    applyTheme(next);
    try { localStorage.setItem('theme', next); } catch {}
}
function updateThemeIcon(theme) {
    document.querySelectorAll('.theme-toggle i').forEach(icon => icon.remove());
    const btns = document.querySelectorAll('.theme-toggle');
    btns.forEach(btn => {
        const i = document.createElement('i');
        i.className = 'bi ' + (theme === 'dark' ? 'bi-moon-stars-fill' : 'bi-sun-fill');
        btn.setAttribute('aria-label', theme === 'dark' ? 'Passer en mode clair' : 'Passer en mode sombre');
        btn.appendChild(i);
    });
}

document.addEventListener('DOMContentLoaded', () => {
    updateThemeIcon(document.documentElement.getAttribute('data-theme') || 'light');

    const bindMenu = (buttonSelector, containerSelector) => {
        document.querySelectorAll(buttonSelector).forEach(button => {
            const container = button.closest(containerSelector);
            if (!container) return;
            const close = () => { container.classList.remove('is-open'); button.setAttribute('aria-expanded', 'false'); };
            button.addEventListener('click', () => {
                const open = container.classList.toggle('is-open');
                button.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            container.querySelectorAll('a').forEach(link => link.addEventListener('click', close));
            document.addEventListener('click', event => { if (!container.contains(event.target)) close(); });
            document.addEventListener('keydown', event => {
                if (event.key === 'Escape' && container.classList.contains('is-open')) { close(); button.focus(); }
            });
        });
    };
    bindMenu('.site-nav-toggle', '.site-nav-menu');
    bindMenu('.admin-section-toggle', '.admin-section-menu');
    document.querySelectorAll('.theme-toggle').forEach(button => {
        button.addEventListener('click', toggleTheme);
    });
});

// ═══════════════════════════════════════════════════════════════
// TOAST NOTIFICATIONS
// ═══════════════════════════════════════════════════════════════

function showToast(message, type = 'info') {
    let container = document.querySelector('.toast-container');
    if (!container) {
        container = document.createElement('div');
        container.className = 'toast-container';
        document.body.appendChild(container);
    }

    const icons = { success: 'bi-check-circle-fill', error: 'bi-exclamation-circle-fill', info: 'bi-info-circle-fill' };
    const icon = icons[type] || icons.info;

    const toast = document.createElement('div');
    toast.className = 'toast-modern toast-' + type;
    const iconElement = document.createElement('i');
    iconElement.className = 'bi ' + icon;
    const textElement = document.createElement('span');
    textElement.className = 'toast-text';
    textElement.textContent = String(message);
    toast.append(iconElement, textElement);
    container.appendChild(toast);

    setTimeout(() => {
        toast.style.animation = 'slideOut 0.3s ease forwards';
        setTimeout(() => toast.remove(), 300);
    }, 4000);
}

// Préférences locales de l’explorateur. Le tableau reste utilisable sans script.
const explorer = document.querySelector('.cloud-explorer');
if (explorer) {
    const switcher = explorer.querySelector('.view-switch');
    const buttons = switcher.querySelectorAll('button');
    function showLayout(value) {
        const layout = value === 'grid' ? 'grid' : 'list';
        explorer.dataset.layout = layout;
        buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.layout === layout)));
    }
    let initial;
    try { initial = localStorage.getItem('cloud-layout'); } catch {}
    showLayout(initial);
    switcher.hidden = false;
    buttons.forEach(button => button.addEventListener('click', () => {
        showLayout(button.dataset.layout);
        try { localStorage.setItem('cloud-layout', button.dataset.layout); } catch {}
    }));
    const tree = explorer.querySelector('.tree-button');
    tree.addEventListener('click', () => {
        tree.setAttribute('aria-expanded', String(tree.getAttribute('aria-expanded') !== 'true'));
    });
    tree.classList.add('ready');
}

const appearance = document.getElementById('appearance');
if (appearance) {
    const nav = document.querySelector('.workspace-nav');
    const savedStyle = nav.dataset.style;
    const preview = () => {
        nav.dataset.style = appearance.elements.ui_style.value;
        appearance.querySelector('[role=status]').textContent = savedStyle === nav.dataset.style
            ? 'Style actuel du compte.' : 'Aperçu du style. Enregistrez pour le conserver.';
    };
    appearance.addEventListener('change', preview);
    window.addEventListener('pageshow', preview);
}
