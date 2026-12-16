<?php /** @var bool $showShareOptions */ ?>
<div class="modal fade" id="shareModal" tabindex="-1" aria-labelledby="shareTitle">
    <div class="modal-dialog modal-modern">
        <form class="modal-content" method="post" action="/php/actions.php">
            <?= Auth::csrfField() ?>
            <input type="hidden" name="action" value="create_share">
            <input type="hidden" name="ajax" value="1">
            <input type="hidden" name="file_id">
            <div class="modal-header">
                <h5 class="modal-title" id="shareTitle"><i class="bi bi-share"></i> Partager le fichier</h5>
                <button type="button" class="btn-close" aria-label="Fermer" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p id="shareFileName" style="font-weight:500;"></p>
                <p id="shareRiskWarning" class="alert-modern alert-warning-modern" hidden>CloudDrop ne vérifie pas les fichiers avec un antivirus. Partagez uniquement des fichiers que vous êtes autorisé à diffuser.</p>
                <div class="share-expiry-picker" data-share-expiry-picker>
                    <div class="share-expiry-mode" aria-label="Type d'expiration">
                        <button type="button" data-expiry-mode="preset"><i class="bi bi-lightning-charge"></i> Durées rapides</button>
                        <button type="button" data-expiry-mode="custom"><i class="bi bi-calendar-event"></i> Date précise</button>
                    </div>
                    <div data-expiry-panel="preset">
                        <label for="shareExpiry">Durée de validité</label>
                        <select id="shareExpiry" name="expiry_hours" class="form-control-modern">
                            <option value="1">1 heure</option>
                            <option value="24" selected>24 heures</option>
                            <option value="168">7 jours</option>
                            <option value="720">30 jours</option>
                        </select>
                    </div>
                    <div data-expiry-panel="custom" hidden>
                        <label for="shareCustomExpiry">Date et heure de fin</label>
                        <div class="share-expiry-date-field"><i class="bi bi-calendar2-week" aria-hidden="true"></i><input type="datetime-local" id="shareCustomExpiry" name="custom_expiry_at" class="form-control-modern" aria-describedby="shareCustomExpiryHelp" disabled></div>
                        <small id="shareCustomExpiryHelp">Choisis l’instant exact où le lien doit expirer.</small>
                    </div>
                </div>
                <?php if ($showShareOptions): ?>
                <div class="form-group-modern">
                    <label for="sharePassword">Mot de passe (facultatif, 8 caractères minimum)</label>
                    <input type="password" id="sharePassword" name="share_password" class="form-control-modern" minlength="8" maxlength="128" autocomplete="new-password">
                </div>
                <div class="form-group-modern">
                    <label for="shareDownloadLimit">Nombre maximal de téléchargements</label>
                    <select id="shareDownloadLimit" name="download_limit" class="form-control-modern">
                        <option value="">Illimité</option>
                        <?php foreach (SHARE_DOWNLOAD_LIMITS as $limit): ?>
                            <option value="<?= (int)$limit ?>"><?= (int)$limit ?> téléchargement<?= (int)$limit > 1 ? 's' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div id="shareResult" hidden>
                    <label style="font-size:0.85rem;font-weight:500;margin-bottom:0.3rem;display:block;">Lien de partage</label>
                    <div class="share-result-row">
                        <input type="text" id="shareLink" class="form-control-modern" readonly aria-label="Lien de partage créé">
                        <button type="button" class="btn-modern btn-primary-modern share-result-copy" data-copy-share-link title="Copier le lien">
                            <i class="bi bi-clipboard" aria-hidden="true"></i><span>Copier</span>
                        </button>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-modern btn-ghost" data-bs-dismiss="modal">Fermer</button>
                <button type="submit" class="btn-modern btn-primary-modern" id="shareBtn"><i class="bi bi-link-45deg"></i> Générer le lien</button>
            </div>
        </form>
    </div>
</div>
