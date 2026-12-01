<section class="card-modern">
    <div class="card-header-modern"><i class="bi bi-people" aria-hidden="true"></i> Comptes utilisateurs</div>
    <div class="card-body-modern p-0">
        <div class="table-responsive admin-table-wrap">
            <table class="table-modern admin-table">
                <thead><tr><th>Utilisateur</th><th>Rôle</th><th>État</th><th>Fichiers</th><th>Espace</th><th>Actions</th></tr></thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                    <?php $userBanned = $u['role'] !== 'superadmin' && !empty($u['is_banned']) && (empty($u['banned_until']) || (int)($u['ban_seconds_remaining'] ?? 0) > 0); ?>
                    <tr>
                        <td data-label="Utilisateur"><strong><?= Ui::escape($u['pseudo']) ?></strong><small class="d-block text-muted">ID : <?= (int)$u['id'] ?></small></td>
                        <td data-label="Rôle">
                            <span class="badge-modern <?= $u['role'] === 'superadmin' ? 'badge-success' : ($u['role'] === 'admin' ? 'badge-danger' : 'badge-primary') ?>"><?= Ui::escape($u['role']) ?></span>
                            <?php if (Auth::isSuperAdmin() && $u['role'] !== 'superadmin'): ?>
                                <form method="POST" action="/admin/index.php?tab=users" class="d-flex gap-1 mt-2">
                                    <?= Auth::csrfField() ?>
                                    <input type="hidden" name="action" value="change_user_role">
                                    <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                    <select name="role" class="form-control-modern" aria-label="Nouveau rôle">
                                        <option value="user" <?= $u['role'] === 'user' ? 'selected' : '' ?>>Utilisateur</option>
                                        <option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Administrateur</option>
                                    </select>
                                    <button class="btn-modern btn-outline-modern btn-sm" type="submit">Appliquer</button>
                                </form>
                            <?php endif; ?>
                        </td>
                        <td data-label="État">
                            <?php if ($userBanned): ?>
                                <span class="badge-modern badge-danger"><?= empty($u['banned_until']) ? 'Banni définitivement' : 'Banni temporairement' ?></span>
                                <small class="d-block text-muted"><?= Ui::escape(SiteControl::banTimeRemaining($u['banned_until'] ?? null, isset($u['ban_seconds_remaining']) ? (int)$u['ban_seconds_remaining'] : null, $u['ban_until_display'] ?? null)) ?></small>
                                <?php if (!empty($u['ban_reason'])): ?><small class="d-block text-muted">Motif : <?= Ui::escape($u['ban_reason']) ?></small><?php endif; ?>
                            <?php else: ?><span class="badge-modern badge-success">Actif</span><?php endif; ?>
                        </td>
                        <td data-label="Fichiers"><?= (int)$u['file_count'] ?></td>
                        <td data-label="Espace"><?= FileManager::formatBytes((int)$u['total_size']) ?></td>
                        <td data-label="Actions">
                            <div class="d-flex flex-wrap gap-2">
                                <?php if ($u['role'] === 'user' || (Auth::isSuperAdmin() && $u['role'] === 'admin')): ?>
                                    <a class="btn-modern btn-outline-modern btn-sm" href="/admin/index.php?tab=bans&amp;user_id=<?= (int)$u['id'] ?>">
                                        <i class="bi bi-person-lock" aria-hidden="true"></i> <?= $userBanned ? 'Gérer le bannissement' : 'Bannir' ?>
                                    </a>
                                <?php endif; ?>
                                <?php if ((int)$u['id'] !== (int)$_SESSION['user_id'] && $u['role'] !== 'superadmin' && ($u['role'] === 'user' || Auth::isSuperAdmin())): ?>
                                    <form method="POST" action="/admin/index.php?tab=users" onsubmit="return confirm('Supprimer ce compte et les données associées ?');">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="delete_user">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <button type="submit" class="btn-modern btn-ghost btn-sm text-danger"><i class="bi bi-trash3"></i> Supprimer</button>
                                    </form>
                                <?php elseif ((int)$u['id'] === (int)$_SESSION['user_id']): ?><span class="badge-modern badge-success">Vous</span>
                                <?php else: ?><span class="badge-modern badge-primary">Protégé</span><?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
