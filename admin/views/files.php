<section class="card-modern">
    <div class="card-header-modern"><i class="bi bi-file-earmark" aria-hidden="true"></i> Fichiers stockés (100 plus récents)</div>
    <div class="card-body-modern p-0">
        <?php if (empty($files)): ?>
            <div class="empty-state"><i class="bi bi-inbox empty-icon"></i><h3>Aucun fichier</h3></div>
        <?php else: ?>
            <div class="table-responsive admin-table-wrap">
                <table class="table-modern admin-table">
                    <thead><tr><th>Fichier</th><th>Utilisateur</th><th>Taille</th><th>Date</th><th>IP</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($files as $f): ?>
                        <tr>
                            <td data-label="Fichier"><div class="file-name"><span class="icon"><?= FileManager::getFileIcon($f['file_extension']) ?></span><span><?= htmlspecialchars($f['original_name'], ENT_QUOTES, 'UTF-8') ?></span></div></td>
                            <td data-label="Utilisateur"><?= htmlspecialchars($f['uploader_name'] ?? (string)$f['user_id'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="Taille"><?= FileManager::formatBytes((int)$f['file_size']) ?></td>
                            <td data-label="Date"><?= date('d/m/Y H:i', strtotime($f['uploaded_at'])) ?></td>
                            <td data-label="Adresse IP" class="d-none d-md-table-cell"><code><?= htmlspecialchars($f['ip_address'] ?? '', ENT_QUOTES, 'UTF-8') ?></code></td>
                            <td data-label="Actions">
                                <div class="d-flex flex-wrap gap-2">
                                    <?php if ($fm->isPreviewable($f['file_extension'])): ?>
                                    <a href="/php/preview.php?id=<?= (int)$f['id'] ?>" class="btn-modern btn-outline-modern btn-sm" aria-label="Aperçu de <?= htmlspecialchars($f['original_name'], ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-eye"></i></a>
                                    <?php endif; ?>
                                    <a href="/php/download_file.php?id=<?= (int)$f['id'] ?>" class="btn-modern btn-outline-modern btn-sm" aria-label="Télécharger <?= htmlspecialchars($f['original_name'], ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-download"></i></a>
                                    <form method="POST" action="/admin/index.php?tab=files" onsubmit="return confirm('Supprimer ce fichier ? Cette action supprime aussi le fichier stocké.');">
                                        <?= Auth::csrfField() ?>
                                        <input type="hidden" name="action" value="delete_file">
                                        <input type="hidden" name="file_id" value="<?= (int)$f['id'] ?>">
                                        <button type="submit" class="btn-modern btn-ghost btn-sm" aria-label="Supprimer <?= htmlspecialchars($f['original_name'], ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-trash3 text-danger"></i></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
