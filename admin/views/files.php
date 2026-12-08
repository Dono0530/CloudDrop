<section class="card-modern">
    <div class="card-header-modern"><i class="bi bi-hdd-stack" aria-hidden="true"></i> Utilisation du stockage</div>
    <div class="card-body-modern">
        <p class="text-muted mb-4">Les administrateurs voient l’utilisation du service sans accéder aux contenus privés. Définissez un quota individuel en Go; laissez le champ vide pour appliquer le quota global de <?= FileManager::formatBytes((int)USER_STORAGE_QUOTA) ?>. Réduire un quota ne supprime aucun fichier et bloque les nouveaux envois jusqu’à repasser sous la limite.</p>
        <?php if (!empty($storageAudit['missing'])): ?>
            <div class="alert alert-warning" role="status"><i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i><?= count($storageAudit['missing']) ?> fichier(s) enregistré(s) sont absents du stockage. Aucun contenu n’est supprimé automatiquement : restaurez-les depuis une sauvegarde ou demandez à leur propriétaire de supprimer l’entrée.</div>
        <?php endif; ?>
        <?php if (empty($storageUsers)): ?>
            <div class="empty-state"><i class="bi bi-inbox empty-icon"></i><h3>Aucun compte</h3></div>
        <?php else: ?>
            <div class="table-responsive admin-table-wrap">
                <table class="table-modern admin-table">
                    <thead><tr><th>Utilisateur</th><th>Rôle</th><th>Fichiers</th><th>Quota par compte</th><th>Espace utilisé</th><th>Dernier envoi</th></tr></thead>
                    <tbody>
                    <?php foreach ($storageUsers as $user): ?>
                        <?php
                            $userQuota = $user['storage_quota_bytes'] === null ? (int)USER_STORAGE_QUOTA : max(1, (int)$user['storage_quota_bytes']);
                            $quotaPercent = min(100, (int)floor(((int)$user['total_size'] / max(1, $userQuota)) * 100));
                        ?>
                        <tr>
                            <td data-label="Utilisateur"><strong><?= Ui::escape($user['pseudo']) ?></strong><small class="d-block text-muted">ID : <?= (int)$user['id'] ?></small></td>
                            <td data-label="Rôle"><span class="badge-modern <?= $user['role'] === 'super_admin' ? 'badge-success' : ($user['role'] === 'admin' ? 'badge-danger' : 'badge-primary') ?>"><?= Ui::escape($user['role']) ?></span></td>
                            <td data-label="Fichiers"><?= (int)$user['file_count'] ?><?php if (!empty($missingByUser[(int)$user['id']])): ?> <span class="badge-modern badge-warning" title="Fichiers absents du stockage"><?= (int)$missingByUser[(int)$user['id']] ?> indisponible(s)</span><?php endif; ?></td>
                            <td data-label="Quota par compte">
                                <form method="POST" action="/admin/index.php?tab=files" class="storage-quota-form">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="set_user_storage_quota">
                                    <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                                    <label class="visually-hidden" for="storageQuota<?= (int)$user['id'] ?>">Quota de <?= Ui::escape($user['pseudo']) ?> en Go</label>
                                    <div class="storage-quota-input"><input id="storageQuota<?= (int)$user['id'] ?>" type="number" name="quota_gb" min="0.1" max="1000000" step="0.1" inputmode="decimal" value="<?= $user['storage_quota_bytes'] === null ? '' : Ui::escape(number_format((int)$user['storage_quota_bytes'] / (1024 ** 3), 2, '.', '')) ?>" placeholder="Global · <?= Ui::escape(number_format((int)USER_STORAGE_QUOTA / (1024 ** 3), 2, '.', '')) ?> Go"><span>Go</span></div>
                                    <button type="submit" class="btn-modern btn-outline-modern btn-sm" title="Enregistrer le quota de <?= Ui::escape($user['pseudo']) ?>"><i class="bi bi-check2" aria-hidden="true"></i><span class="visually-hidden">Enregistrer</span></button>
                                </form>
                                <small class="d-block text-muted mt-1">Actuel : <?= FileManager::formatBytes($userQuota) ?><?= $user['storage_quota_bytes'] === null ? ' · global' : '' ?></small>
                            </td>
                            <td data-label="Espace utilisé">
                                <strong><?= FileManager::formatBytes((int)$user['total_size']) ?> / <?= FileManager::formatBytes($userQuota) ?></strong>
                                <div class="progress-modern storage-user-progress" role="progressbar" aria-label="Utilisation de <?= Ui::escape($user['pseudo']) ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $quotaPercent ?>"><div class="progress-bar-modern" style="width:<?= $quotaPercent ?>%"></div></div>
                            </td>
                            <td data-label="Dernier envoi"><?= $user['last_upload'] ? Ui::formatDate($user['last_upload'], 'd/m/Y H:i') : 'Aucun' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
