<?php
$adminNavigation = [
    'overview' => ['bi-grid-1x2', 'Vue d’ensemble'],
    'files' => ['bi-hdd-stack', 'Stockage'],
    'users' => ['bi-people', 'Utilisateurs'],
    'admins' => ['bi-shield-lock', 'Administrateurs'],
    'bans' => ['bi-person-lock', 'Bannissements'],
    'activity' => ['bi-lightning-charge', 'Journal d’activité'],
    'settings' => ['bi-sliders', 'Disponibilité'],
];
?>
<nav class="admin-section-nav" aria-label="Sections d’administration">
    <div class="admin-breadcrumb" aria-label="Fil d’Ariane">
        <a href="/admin/index.php?tab=overview"><i class="bi bi-shield-lock" aria-hidden="true"></i> Administration</a>
        <span aria-hidden="true">/</span>
        <span aria-current="page"><?= Ui::escape($adminNavigation[$tab][1] ?? 'Vue d’ensemble') ?></span>
    </div>
    <div class="admin-section-menu">
        <button type="button" class="admin-section-toggle" aria-expanded="false" aria-controls="adminSectionLinks">
            <i class="bi bi-list" aria-hidden="true"></i> Sections d’administration
        </button>
        <div id="adminSectionLinks" class="admin-section-links">
            <?php foreach ($adminNavigation as $key => [$icon, $label]): ?>
                <?php if ($key === 'admins' && !Auth::isSuperAdmin()) continue; ?>
                <a href="/admin/index.php?tab=<?= rawurlencode($key) ?>"
                   class="admin-section-link<?= $tab === $key ? ' active' : '' ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>>
                    <i class="bi <?= Ui::escape($icon) ?>" aria-hidden="true"></i>
                    <span><?= Ui::escape($label) ?></span>
                    <?php if ($key === 'bans'): ?><span class="badge-modern <?= count($activeBans) ? 'badge-danger' : 'badge-success' ?>"><?= count($activeBans) ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
</nav>
