<section class="d-grid gap-4">
    <div class="card-modern">
        <div class="card-header-modern"><i class="bi bi-person-slash" aria-hidden="true"></i> Suspendre un compte</div>
        <div class="card-body-modern">
            <?php if (empty($banCandidates)): ?>
                <p class="mb-0 text-muted">Tous les comptes pouvant être suspendus sont déjà suspendus.</p>
            <?php else: ?>
                <form method="POST" action="/admin/index.php?tab=bans" class="row g-3 align-items-end" data-confirm="Suspendre ce compte ?" data-confirm-title="Confirmer la suspension" data-confirm-tone="danger" data-confirm-button="Bannir">
                    <?= Auth::csrfField() ?>
                    <input type="hidden" name="action" value="ban_user">
                    <div class="col-12 col-md-4">
                        <label for="banUserId" class="form-label">Compte</label>
                        <select id="banUserId" name="user_id" class="form-control-modern" required>
                            <option value="">Choisir un compte</option>
                            <?php foreach ($banCandidates as $candidate): ?>
                                <option value="<?= (int)$candidate['id'] ?>" <?= (int)($_GET['user_id'] ?? 0) === (int)$candidate['id'] ? 'selected' : '' ?>>
                                    <?= Ui::escape($candidate['pseudo']) ?><?= $candidate['role'] === 'admin' ? ' — administrateur' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="banDuration" class="form-label">Durée</label>
                        <select id="banDuration" name="duration" class="form-control-modern" required>
                            <option value="3600">1 heure</option><option value="86400">24 heures</option>
                            <option value="604800">7 jours</option><option value="2592000">30 jours</option>
                            <option value="permanent">Permanent</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label for="banReason" class="form-label">Motif (facultatif)</label>
                        <input id="banReason" name="ban_reason" class="form-control-modern" maxlength="255">
                    </div>
                    <div class="col-12 col-md-2"><button type="submit" class="btn-modern btn-danger-modern w-100"><i class="bi bi-person-slash"></i> Bannir</button></div>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="card-modern">
        <div class="card-header-modern"><i class="bi bi-person-lock" aria-hidden="true"></i> Bannissements actifs <span class="badge-modern badge-danger ms-2"><?= count($activeBans) ?></span></div>
        <div class="card-body-modern p-0">
            <?php if (empty($activeBans)): ?>
                <div class="empty-state">
                    <i class="bi bi-shield-check empty-icon text-success"></i>
                    <h3>Aucun bannissement actif</h3>
                    <p>Les suspensions et leurs durées se gèrent dans cette section.</p>
                    <a href="?tab=users" class="btn-modern btn-outline-modern mt-3"><i class="bi bi-people"></i> Voir les utilisateurs</a>
                </div>
            <?php else: ?>
                <div class="table-responsive admin-table-wrap">
                    <table class="table-modern admin-table">
                        <thead><tr><th>Utilisateur</th><th>Fin</th><th>Motif</th><th>Modifier ou lever</th></tr></thead>
                        <tbody>
                        <?php foreach ($activeBans as $u): ?>
                            <tr>
                                <td data-label="Utilisateur"><strong><?= Ui::escape($u['pseudo']) ?></strong><small class="d-block"><?= empty($u['banned_until']) ? 'Permanent' : 'Temporaire' ?></small></td>
                                <td data-label="Fin du bannissement">
                                    <?php if (empty($u['banned_until'])): ?>
                                        <span class="badge-modern badge-danger">Aucune date de fin</span>
                                    <?php else: ?>
                                        <strong><?= Ui::escape(Ui::formatDate($u['banned_until'], 'd/m/Y à H:i')) ?></strong>
                                        <small class="d-block text-muted"><?= Ui::escape(SiteControl::banTimeRemaining($u['banned_until'], (int)($u['ban_seconds_remaining'] ?? 0), Ui::formatDate($u['banned_until'], 'd/m/Y à H:i'))) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Motif"><?= Ui::escape(trim((string)($u['ban_reason'] ?? '')) !== '' ? $u['ban_reason'] : 'Aucun motif indiqué') ?></td>
                                <td data-label="Actions">
                                    <form method="POST" action="/admin/index.php?tab=bans" class="d-grid gap-2 mb-2" data-confirm="Modifier ce bannissement ?" data-confirm-title="Confirmer le changement">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="change_ban">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <label class="visually-hidden" for="duration-<?= (int)$u['id'] ?>">Nouvelle durée pour <?= Ui::escape($u['pseudo']) ?></label>
                                        <select id="duration-<?= (int)$u['id'] ?>" name="duration" class="form-control-modern" required>
                                            <option value="" selected disabled>Nouvelle durée</option>
                                            <option value="3600">1 heure</option><option value="86400">24 heures</option>
                                            <option value="604800">7 jours</option><option value="2592000">30 jours</option>
                                            <option value="permanent">Permanent</option>
                                        </select>
                                        <input type="text" name="ban_reason" class="form-control-modern" maxlength="255" value="<?= Ui::escape($u['ban_reason'] ?? '') ?>" aria-label="Motif pour <?= Ui::escape($u['pseudo']) ?>" placeholder="Motif (facultatif)">
                                        <button type="submit" class="btn-modern btn-outline-modern btn-sm"><i class="bi bi-pencil-square"></i> Modifier</button>
                                    </form>
                                    <form method="POST" action="/admin/index.php?tab=bans" data-confirm="Lever le bannissement de ce compte ?" data-confirm-title="Confirmer la levée" data-confirm-button="Lever le bannissement">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="unban_user">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <button type="submit" class="btn-modern btn-ghost btn-sm"><i class="bi bi-unlock"></i> Lever le bannissement</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</section>
