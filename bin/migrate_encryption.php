<?php
declare(strict_types=1);

/** Convertit les données legacy vers le format chiffré CloudDrop. */
if (PHP_SAPI !== 'cli') {
    // Ce garde reste nécessaire même avec le refus Apache du dossier /bin.
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../includes/CryptoManager.php';

$options = getopt('', ['dry-run', 'batch::', 'help']);
if (isset($options['help'])) {
    fwrite(STDOUT, "Usage : php bin/migrate_encryption.php [--dry-run] [--batch=25]\n");
    exit(0);
}
$dryRun = array_key_exists('dry-run', $options);
$batch = isset($options['batch']) ? max(1, min(500, (int)$options['batch'])) : 25;
if (!CryptoManager::isRequired()) {
    fwrite(STDERR, "Activez ENCRYPTION_REQUIRED et définissez ENCRYPTION_KEY_FILE avant la migration.\n");
    exit(1);
}

$db = Database::getInstance();
$uploadDirectory = realpath(UPLOAD_DIR);
if ($uploadDirectory === false) {
    fwrite(STDERR, "Le dossier uploads est inaccessible.\n");
    exit(1);
}
$uploadDirectory .= DIRECTORY_SEPARATOR;

/** @param array<string,mixed> $row */
function legacy_file_path(array $row, string $uploadDirectory): string {
    $filename = basename((string)($row['filename'] ?? ''));
    if ($filename === '' || $filename === '.' || $filename === '..') throw new RuntimeException('Nom de stockage invalide pour l’identifiant #' . (int)$row['id']);
    $path = realpath($uploadDirectory . $filename);
    if ($path === false || is_link($path) || !is_file($path) || !str_starts_with($path, $uploadDirectory)) {
        throw new RuntimeException('Fichier legacy introuvable pour l’identifiant #' . (int)$row['id']);
    }
    return $path;
}

$folders = $db->fetchAll('SELECT id, name FROM folders WHERE name_encrypted IS NULL OR name_encrypted = ? ORDER BY id ASC LIMIT ?', ['', $batch]);
foreach ($folders as $folder) {
    $id = (int)$folder['id'];
    if ($dryRun) {
        fwrite(STDOUT, "[dry-run] dossier #{$id} à chiffrer\n");
        continue;
    }
    $ciphertext = CryptoManager::encryptName((string)$folder['name'], 'folder:' . $id);
    $db->execute("UPDATE folders SET name = '[chiffré]', name_encrypted = ?, encryption_version = 1 WHERE id = ? AND (name_encrypted IS NULL OR name_encrypted = '')", [$ciphertext, $id]);
    fwrite(STDOUT, "Dossier #{$id} chiffré\n");
}

$files = $db->fetchAll("SELECT id, filename, original_name, file_size FROM files WHERE deleted_at IS NULL AND (encryption_state IS NULL OR encryption_state <> 'encrypted') ORDER BY id ASC LIMIT ?", [$batch]);
foreach ($files as $file) {
    $id = (int)$file['id'];
    try {
        $path = legacy_file_path($file, $uploadDirectory);
        $size = filesize($path);
        if ($size === false || $size < 1) throw new RuntimeException('Taille legacy invalide pour #' . $id);
        $required = $size + (int)ceil($size / ENCRYPTION_BLOCK_SIZE) * 16 + 1048576;
        $free = disk_free_space(dirname($path));
        if ($free === false || $free < $required) throw new RuntimeException('Espace disque insuffisant pour #' . $id);
        if ($dryRun) {
            fwrite(STDOUT, "[dry-run] fichier #{$id}, " . $size . " octets à chiffrer\n");
            continue;
        }

        $context = 'file:' . (string)$file['filename'];
        $key = CryptoManager::newDataKey($context);
        $temporaryPath = $path . '.encrypting-' . $id;
        if (file_exists($temporaryPath)) throw new RuntimeException('Fichier temporaire déjà présent pour #' . $id);
        $result = CryptoManager::encryptFile($path, $temporaryPath, $key['dek']);
        if (!CryptoManager::verifyEncryptedFile($temporaryPath, $key['wrapped_dek'], $context, $result['sha256'])) {
            @unlink($temporaryPath);
            throw new RuntimeException('Vérification d’intégrité échouée pour #' . $id);
        }

        $backupPath = $path . '.legacy-' . $id;
        if (!rename($path, $backupPath) || !rename($temporaryPath, $path)) {
            if (is_file($backupPath) && !is_file($path)) @rename($backupPath, $path);
            @unlink($temporaryPath);
            throw new RuntimeException('Bascule atomique impossible pour #' . $id);
        }
        try {
            $encryptedName = CryptoManager::encryptName((string)$file['original_name'], $context);
            $db->execute("UPDATE files SET original_name = '[chiffré]', original_name_encrypted = ?, encryption_state = 'encrypted', encryption_version = 1, encryption_block_size = ?, encrypted_dek = ?, plain_sha256 = ? WHERE id = ?", [$encryptedName, $result['block_size'], $key['wrapped_dek'], $result['sha256'], $id]);
            if (!unlink($backupPath)) throw new RuntimeException('Ancien fichier chiffré mais nettoyage impossible pour #' . $id);
        } catch (Throwable $e) {
            @rename($path, $temporaryPath);
            @rename($backupPath, $path);
            @unlink($temporaryPath);
            throw $e;
        }
        fwrite(STDOUT, "Fichier #{$id} chiffré et vérifié\n");
    } catch (Throwable $e) {
        fwrite(STDERR, "ERREUR fichier #{$id} : " . $e->getMessage() . "\n");
        exit(2);
    }
}

fwrite(STDOUT, $dryRun ? "Analyse terminée.\n" : "Lot terminé. Relancez le script jusqu’à ce qu’il n’y ait plus de fichier legacy.\n");
