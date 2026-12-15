<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/UploadSchema.php';

try {
    UploadSchema::assertReady();
    fwrite(STDOUT, "Schéma CloudDrop prêt pour les uploads chiffrés, les niveaux de risque et les empreintes SHA-256.\n");
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
