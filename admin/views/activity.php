<section class="card-modern">
    <div class="card-header-modern"><i class="bi bi-lightning-charge" aria-hidden="true"></i> Journal d’activité — 30 dernières entrées</div>
    <div class="card-body-modern p-0">
        <?php if (empty($activity)): ?>
            <div class="empty-state"><i class="bi bi-inbox empty-icon"></i><h3>Aucune activité</h3></div>
        <?php else: ?>
            <?php $actionLabels = ['upload' => 'Envoi', 'delete' => 'Suppression', 'login' => 'Connexion', 'logout' => 'Déconnexion', 'admin_user_ban' => 'Bannissement', 'admin_user_unban' => 'Levée du bannissement', 'admin_site_controls' => 'Réglages du service']; ?>
            <div class="table-responsive admin-table-wrap">
                <table class="table-modern admin-table">
                    <thead><tr><th>Utilisateur</th><th>Action</th><th>Détails</th><th>Adresse IP</th><th>Date</th></tr></thead>
                    <tbody>
                    <?php foreach ($activity as $act): ?>
                        <tr>
                            <td data-label="Utilisateur"><?= htmlspecialchars($act['pseudo'] ?? 'Inconnu', ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="Action"><?= htmlspecialchars($actionLabels[$act['action']] ?? $act['action'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="Détails"><?= htmlspecialchars($act['details'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="Adresse IP" class="d-none d-md-table-cell"><code><?= htmlspecialchars($act['ip_address'] ?? '', ENT_QUOTES, 'UTF-8') ?></code></td>
                            <td data-label="Date"><?= date('d/m/Y H:i:s', strtotime($act['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
