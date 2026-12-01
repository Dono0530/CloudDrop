<?php
$adminNavigation = [
    'overview' => ['bi-grid-1x2', 'Vue d’ensemble'],
    'files' => ['bi-file-earmark', 'Fichiers'],
    'users' => ['bi-people', 'Utilisateurs'],
    'bans' => ['bi-person-lock', 'Bannissements'],
    'activity' => ['bi-lightning-charge', 'Journal d’activité'],
    'settings' => ['bi-sliders', 'Disponibilité'],
];
?>
<nav class="admin-section-nav" aria-label="Sections d’administration">
    <details class="admin-section-menu">
        <summary class="admin-section-toggle"><i class="bi bi-list" aria-hidden="true"></i> Sections d’administration</summary>
        <div class="admin-section-links">
            <?php foreach ($adminNavigation as $key => [$icon, $label]): ?>
                <a href="/admin/index.php?tab=<?= rawurlencode($key) ?>"
                   class="admin-section-link<?= $tab === $key ? ' active' : '' ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>>
                    <i class="bi <?= htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') ?>" aria-hidden="true"></i>
                    <span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if ($key === 'bans'): ?><span class="badge-modern <?= count($activeBans) ? 'badge-danger' : 'badge-success' ?>"><?= count($activeBans) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    </details>
</nav>
