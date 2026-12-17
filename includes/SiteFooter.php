<?php
/**
 * Pied de page commun CloudDrop.
 */
require_once __DIR__ . '/LegalPages.php';
?>
<footer class="site-footer">
    <nav class="site-footer-links" aria-label="Liens de pied de page">
        <a href="/index.php">Accueil</a>
        <?php if (Mailer::enabled()): ?><a href="mailto:<?= Ui::escape(MAIL_ADDRESS) ?>">Support CloudDrop</a><?php endif; ?>
        <?php foreach (LegalPages::DOCUMENTS as $documentKey => [$documentTitle]): ?>
            <a href="<?= LegalPages::url($documentKey) ?>"><?= Ui::escape(LegalPages::SHORT_LABELS[$documentKey] ?? $documentTitle) ?></a>
        <?php endforeach; ?>
    </nav>
    <span class="site-footer-copyright">&copy; CloudDrop - Tous droits réservés</span>
</footer>
<script src="<?= Ui::asset('/js/password-visibility.js') ?>" defer></script>
<script src="<?= Ui::asset('/js/app-dialogs.js') ?>" defer></script>
