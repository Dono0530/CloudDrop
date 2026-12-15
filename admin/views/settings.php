<section class="row g-3">
    <div class="col-12 col-xl-7">
        <div class="card-modern">
            <div class="card-header-modern"><i class="bi bi-sliders" aria-hidden="true"></i> Disponibilité du service</div>
            <div class="card-body-modern">
                <form method="POST" action="/admin/index.php?tab=settings">
                    <?= Auth::csrfField() ?>
                    <input type="hidden" name="action" value="save_controls">
                    <input type="hidden" name="maintenance_mode" value="0">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="maintenance_mode" name="maintenance_mode" value="1" <?= $controls['maintenance_mode'] === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="maintenance_mode"><strong>Mode maintenance</strong></label>
                        <div class="text-muted small">Les visiteurs et les comptes standards verront la page de maintenance.</div>
                    </div>
                    <input type="hidden" name="uploads_disabled" value="0">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="uploads_disabled" name="uploads_disabled" value="1" <?= $controls['uploads_disabled'] === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="uploads_disabled"><strong>Bloquer les uploads</strong></label>
                        <div class="text-muted small">Bloque les nouveaux transferts, y compris les morceaux en cours.</div>
                    </div>
                    <input type="hidden" name="downloads_disabled" value="0">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="downloads_disabled" name="downloads_disabled" value="1" <?= $controls['downloads_disabled'] === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="downloads_disabled"><strong>Bloquer téléchargements et aperçus</strong></label>
                        <div class="text-muted small">Bloque téléchargements, aperçus privés et liens partagés.</div>
                    </div>
                    <input type="hidden" name="block_elevated_share_links" value="0">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" id="block_elevated_share_links" name="block_elevated_share_links" value="1" <?= $controls['block_elevated_share_links'] === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="block_elevated_share_links"><strong>Bloquer les liens pour les fichiers à risque</strong></label>
                        <div class="text-muted small">Désactivé par défaut. Bloque la création et l’accès aux liens de partage de fichiers signalés.</div>
                    </div>
                    <label class="form-label" for="maintenance_message">Message affiché pendant la maintenance</label>
                    <textarea class="form-control-modern w-100 mb-3" id="maintenance_message" name="maintenance_message" rows="3" maxlength="300"><?= Ui::escape($controls['maintenance_message']) ?></textarea>
                    <button class="btn-modern btn-primary-modern" type="submit"><i class="bi bi-check-lg"></i> Enregistrer</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-12 col-xl-5">
        <div class="card-modern mb-3">
            <div class="card-header-modern"><i class="bi bi-activity" aria-hidden="true"></i> État actuel</div>
            <div class="card-body-modern">
                <p>Site : <span class="badge-modern <?= $controls['maintenance_mode'] === '1' ? 'badge-danger' : 'badge-success' ?>"><?= $controls['maintenance_mode'] === '1' ? 'Maintenance' : 'En ligne' ?></span></p>
                <p>Uploads : <span class="badge-modern <?= $controls['uploads_disabled'] === '1' ? 'badge-warning' : 'badge-success' ?>"><?= $controls['uploads_disabled'] === '1' ? 'Bloqués' : 'Autorisés' ?></span></p>
                <p>Téléchargements : <span class="badge-modern <?= $controls['downloads_disabled'] === '1' ? 'badge-warning' : 'badge-success' ?>"><?= $controls['downloads_disabled'] === '1' ? 'Bloqués' : 'Autorisés' ?></span></p>
                <p class="small text-muted mb-0">Les changements s’appliquent aux requêtes suivantes.</p>
            </div>
        </div>
        <div class="alert-modern alert-info-modern"><i class="bi bi-shield-check"></i><div>Les bannissements et changements de disponibilité sont consignés dans le journal d’activité.</div></div>
    </div>
</section>
