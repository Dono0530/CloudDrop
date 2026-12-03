<?php
declare(strict_types=1);

/** Contrôle non destructif de la cohérence entre la base et uploads/. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/FileManager.php';

$options = getopt('', ['json', 'purge-missing', 'confirm', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage : php bin/check_storage.php [--json] [--purge-missing --confirm]\n");
    fwrite(STDOUT, "Contrôle les enregistrements sans modifier la base ou le stockage.\n");
    fwrite(STDOUT, "--purge-missing masque uniquement les enregistrements dont le contenu est absent.\n");
    exit(0);
}

$manager = new FileManager();
$audit = $manager->auditStorage();
if (isset($options['purge-missing'])) {
    if (!isset($options['confirm'])) {
        fwrite(STDERR, "Ajoutez --confirm pour masquer les enregistrements indisponibles.\n");
        exit(1);
    }

    $database = Database::getInstance();
    $removed = 0;
    foreach ($audit['missing'] as $file) {
        $removed += $database->execute(
            'UPDATE files SET deleted_at = NOW(), deleted_by = NULL WHERE id = ? AND deleted_at IS NULL',
            [(int)$file['id']]
        );
    }
    fwrite(STDOUT, "Enregistrements indisponibles masqués : {$removed}.\n");
    exit(0);
}

if (isset($options['json'])) {
    fwrite(STDOUT, json_encode($audit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
} else {
    fwrite(STDOUT, "Fichiers contrôlés : {$audit['checked']}; indisponibles : " . count($audit['missing']) . ".\n");
    foreach ($audit['missing'] as $file) {
        fwrite(STDOUT, "- ID #{$file['id']} · propriétaire #{$file['user_id']} · "
            . FileManager::formatBytes($file['file_size']) . " · envoyé le {$file['uploaded_at']}\n");
    }
}

exit($audit['missing'] === [] ? 0 : 2);
