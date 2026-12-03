<section class="card-modern">
    <div class="card-header-modern"><i class="bi bi-hdd-stack" aria-hidden="true"></i> Utilisation du stockage</div>
    <div class="card-body-modern">
        <p class="text-muted mb-4">Les administrateurs voient l’utilisation du service, sans accès aux noms, contenus, aperçus ni téléchargements des fichiers privés.</p>
        <?php if (!empty($storageAudit['missing'])): ?>
            <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i><?= count($storageAudit['missing']) ?> fichier(s) enregistré(s) sont absents du stockage. Aucun contenu n’est supprimé automatiquement : restaurez-les depuis une sauvegarde ou demandez à leur propriétaire de supprimer l’entrée.</div>
        <?php endif; ?>
        <?php if (empty($storageUsers)): ?>
            <div class="empty-state"><i class="bi bi-inbox empty-icon"></i><h3>Aucun compte</h3></div>
        <?php else: ?>
            <div class="table-responsive admin-table-wrap">
                <table class="table-modern admin-table">
                    <thead><tr><th>Utilisateur</th><th>Rôle</th><th>Fichiers</th><th>Espace utilisé</th><th>Dernier envoi</th></tr></thead>
                    <tbody>
                    <?php foreach ($storageUsers as $user): ?>
                        <tr>
                            <td data-label="Utilisateur"><strong><?= Ui::escape($user['pseudo']) ?></strong><small class="d-block text-muted">ID : <?= (int)$user['id'] ?></small></td>
                            <td data-label="Rôle"><span class="badge-modern <?= $user['role'] === 'super_admin' ? 'badge-success' : ($user['role'] === 'admin' ? 'badge-danger' : 'badge-primary') ?>"><?= Ui::escape($user['role']) ?></span></td>
                            <td data-label="Fichiers"><?= (int)$user['file_count'] ?><?php if (!empty($missingByUser[(int)$user['id']])): ?> <span class="badge-modern badge-warning" title="Fichiers absents du stockage"><?= (int)$missingByUser[(int)$user['id']] ?> indisponible(s)</span><?php endif; ?></td>
                            <td data-label="Espace utilisé"><?= FileManager::formatBytes((int)$user['total_size']) ?> / <?= FileManager::formatBytes(USER_STORAGE_QUOTA) ?></td>
                            <td data-label="Dernier envoi"><?= $user['last_upload'] ? Ui::formatDate($user['last_upload'], 'd/m/Y H:i') : 'Aucun' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
