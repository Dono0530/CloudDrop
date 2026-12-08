<?php if (!Auth::isSuperAdmin()) { render_error_page(403); } ?>
<section class="d-grid gap-4">
    <div class="card-modern admin-promotion-card">
        <div class="card-header-modern"><i class="bi bi-person-plus" aria-hidden="true"></i> Ajouter un administrateur</div>
        <div class="card-body-modern">
            <p class="text-muted">Choisissez un utilisateur existant, puis confirmez avec votre mot de passe. Le compte ne peut pas s’auto-promouvoir.</p>
            <form method="POST" action="/admin/index.php?tab=admins" class="row g-3 align-items-end" data-superadmin-password data-superadmin-title="Confirmer la promotion" data-superadmin-message="Saisissez votre mot de passe super-admin pour accorder les droits d’administration.">
                <?= Auth::csrfField() ?>
                <input type="hidden" name="action" value="change_user_role">
                <input type="hidden" name="role" value="admin">
                <div class="col-12 col-md-5">
                    <label class="form-label" for="adminTargetPseudo">Utilisateur</label>
                    <div class="admin-autocomplete-control">
                        <input id="adminTargetPseudo" name="target_pseudo" class="form-control-modern" autocomplete="off" required
                            role="combobox" aria-autocomplete="list" aria-controls="adminCandidateSuggestions" aria-expanded="false" placeholder="Rechercher un pseudo…">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <div id="adminCandidateSuggestions" class="admin-autocomplete-suggestions" role="listbox" aria-label="Utilisateurs à promouvoir" hidden></div>
                    </div>
                    <datalist id="adminCandidateList">
                        <?php foreach ($users as $candidate): ?>
                            <?php if ($candidate['role'] === 'user'): ?><option value="<?= Ui::escape($candidate['pseudo']) ?>"></option><?php endif; ?>
                        <?php endforeach; ?>
                    </datalist>
                </div>
                <div class="col-12 col-md-7"><button class="btn-modern btn-primary-modern w-100" type="submit"><i class="bi bi-shield-plus"></i> Promouvoir</button></div>
            </form>
        </div>
    </div>

    <div class="card-modern">
        <div class="card-header-modern"><i class="bi bi-shield-lock" aria-hidden="true"></i> Administrateurs</div>
        <div class="card-body-modern p-0">
            <div class="table-responsive admin-table-wrap">
                <table class="table-modern admin-table">
                    <thead><tr><th>Compte</th><th>Rôle</th><th>Création</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php foreach ($users as $user): ?>
                        <?php if (!in_array($user['role'], ['admin', 'super_admin'], true)) continue; ?>
                        <tr>
                            <td data-label="Compte"><strong><?= Ui::escape($user['pseudo']) ?></strong><small class="d-block text-muted">ID : <?= (int)$user['id'] ?></small></td>
                            <td data-label="Rôle"><span class="badge-modern <?= $user['role'] === 'super_admin' ? 'badge-success' : 'badge-danger' ?>"><?= Ui::escape($user['role']) ?></span></td>
                            <td data-label="Création"><?= Ui::formatDate($user['created_at'], 'd/m/Y H:i') ?></td>
                            <td data-label="Action">
                                <?php if ($user['role'] === 'admin'): ?>
                                    <form method="POST" action="/admin/index.php?tab=admins" class="d-flex flex-wrap gap-2" data-superadmin-password data-superadmin-title="Retirer les droits administrateur" data-superadmin-message="Saisissez votre mot de passe super-admin pour confirmer le retrait de ce rôle.">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="change_user_role">
                                        <input type="hidden" name="user_id" value="<?= (int)$user['id'] ?>">
                                        <input type="hidden" name="role" value="user">
                                        <button class="btn-modern btn-ghost btn-sm text-danger" type="submit"><i class="bi bi-person-dash"></i> Retirer le rôle</button>
                                    </form>
                                <?php else: ?><span class="badge-modern badge-success">Compte protégé</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>
