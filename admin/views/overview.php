<section aria-labelledby="adminOverviewTitle">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
        <h2 id="adminOverviewTitle" class="h4 mb-0">Vue d’ensemble</h2>
        <span class="badge-modern <?= count($activeBans) ? 'badge-danger' : 'badge-success' ?>">
            <?= count($activeBans) ?> bannissement(s) actif(s)
        </span>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="stat-card stat-primary h-100"><div class="stat-icon"><i class="bi bi-file-earmark-fill"></i></div><div class="stat-value"><?= (int)$globalStats['total_files'] ?></div><div class="stat-label">Fichiers stockés</div></div></div>
        <div class="col-6 col-xl-3"><div class="stat-card stat-accent h-100"><div class="stat-icon"><i class="bi bi-hdd-fill"></i></div><div class="stat-value"><?= FileManager::formatBytes((int)$globalStats['total_size']) ?></div><div class="stat-label">Stockage utilisé</div></div></div>
        <div class="col-6 col-xl-3"><div class="stat-card stat-success h-100"><div class="stat-icon"><i class="bi bi-people-fill"></i></div><div class="stat-value"><?= count($users) ?></div><div class="stat-label">Comptes</div></div></div>
        <div class="col-6 col-xl-3"><div class="stat-card stat-warning h-100"><div class="stat-icon"><i class="bi bi-lightning-charge-fill"></i></div><div class="stat-value"><?= count($activity) ?></div><div class="stat-label">Actions récentes</div></div></div>
    </div>
    <div class="card-modern">
        <div class="card-header-modern"><i class="bi bi-clock-history"></i> Dernières actions
            <a class="ms-auto" href="?tab=activity">Voir le journal</a>
        </div>
        <div class="card-body-modern">
            <?php if (!$activity): ?><p>Aucune activité enregistrée.</p><?php endif; ?>
            <?php foreach (array_slice($activity, 0, 5) as $entry): ?>
                <div class="console-event">
                    <i class="bi bi-person-circle" aria-hidden="true"></i>
                    <strong><?= Ui::escape($entry['pseudo'] ?? 'Inconnu') ?></strong>
                    <span><?= Ui::escape($actionLabels[$entry['action']] ?? $entry['action']) ?></span>
                    <time><?= Ui::formatDate($entry['created_at'], 'd/m à H:i') ?></time>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
