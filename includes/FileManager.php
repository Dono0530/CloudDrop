<?php
/**
 * FILEMANAGER - Gestion des fichiers, dossiers, partages
 */

require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/UploadPolicy.php';

class FileManager {

    private Database $db;
    private ?bool $fileCryptoColumnsAvailable = null;

    public function __construct() { $this->db = Database::getInstance(); }

    // ── FICHIERS ──────────────────────────────────────────────────

    /** @param array{wrapped_dek?:string,version?:int,block_size?:int,sha256?:string} $crypto */
    public function recordUpload(
        string $filename,
        int $userId,
        int $fileSize,
        string $originalName,
        int $folderId = 0,
        array $crypto = [],
        string $mimeType = 'application/octet-stream',
        string $riskLevel = 'normal',
        string $extension = ''
    ): array {
        $ext = preg_match('/^[a-z0-9]{1,20}$/D', strtolower($extension)) ? strtolower($extension) : '';
        if (!in_array($riskLevel, ['normal', 'elevated'], true)) $riskLevel = 'normal';
        $ip = clouddrop_client_ip();
        $encrypted = !empty($crypto['wrapped_dek']);
        if (!preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~iD', $mimeType)) {
            throw new InvalidArgumentException('Type MIME invalide.');
        }
        if (CryptoManager::isRequired() && !$encrypted) throw new RuntimeException('Le chiffrement du fichier est requis.');
        if ($encrypted) {
            $encryptedName = CryptoManager::encryptName($originalName, 'file:' . $filename);
            $id = $this->db->insert(
                "INSERT INTO files (filename, original_name, original_name_encrypted, user_id, file_size, file_extension, mime_type, risk_level, ip_address, folder_id, uploaded_at, encryption_state, encryption_version, encryption_block_size, encrypted_dek, plain_sha256, sha256)
                 VALUES (?, '[chiffré]', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'encrypted', ?, ?, ?, ?, ?)",
                [$filename, $encryptedName, $userId, $fileSize, $ext, $mimeType, $riskLevel, $ip, $folderId, (int)($crypto['version'] ?? 1), (int)($crypto['block_size'] ?? ENCRYPTION_BLOCK_SIZE), $crypto['wrapped_dek'], $crypto['sha256'] ?? null, $crypto['sha256'] ?? null]
            );
        } else {
            $id = $this->db->insert(
                "INSERT INTO files (filename, original_name, user_id, file_size, file_extension, mime_type, risk_level, ip_address, folder_id, uploaded_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
                [$filename, $originalName, $userId, $fileSize, $ext, $mimeType, $riskLevel, $ip, $folderId]
            );
        }
        // Les journaux administratifs ne doivent jamais divulguer un nom de fichier privé.
        $activityFolderId = $folderId > 0 ? $folderId : null;
        $this->db->insert("INSERT INTO activity_log (user_id, action, details, ip_address, folder_id, created_at) VALUES (?, 'upload', ?, ?, ?, NOW())",
            [$userId, 'Fichier ajouté (' . self::formatBytes($fileSize) . ', risque : ' . ($riskLevel === 'elevated' ? 'élevé' : 'normal') . ')', $ip, $activityFolderId]);
        return $this->getFileById((int)$id) ?? [];
    }

    public function getFiles(array $filters = []): array {
        $visibleUserId = array_key_exists('visible_to_user_id', $filters) ? (int)$filters['visible_to_user_id'] : null;
        $searchInMemory = !empty($filters['search']) && CryptoManager::isRequired();
        $sql = "SELECT f.*, u.pseudo as uploader_name, u.avatar_filename as uploader_avatar_filename FROM files f LEFT JOIN users u ON f.user_id = u.id WHERE f.deleted_at IS NULL";
        $params = [];
        if (!empty($filters['user_id'])) {
            $sql .= " AND f.user_id = ?";
            $params[] = (int)$filters['user_id'];
        }
        if (array_key_exists('folder_id', $filters)) {
            $sql .= " AND f.folder_id = ?";
            $params[] = (int)$filters['folder_id'];
        }
        if ($visibleUserId !== null) {
            $sql .= " AND (f.user_id = ? OR f.folder_id IN (SELECT id FROM accessible_folders))";
            $params[] = $visibleUserId;
        }
        if (!empty($filters['search']) && !$searchInMemory) {
            $sql .= " AND (f.original_name LIKE ? OR f.filename LIKE ?)";
            $search = '%' . $filters['search'] . '%';
            $params[] = $search;
            $params[] = $search;
        }
        if (!empty($filters['extension'])) {
            $sql .= " AND f.file_extension = ?";
            $params[] = $filters['extension'];
        }

        $sort = $filters['sort'] ?? 'date_desc';
        $sql .= match ($sort) {
            'date_asc' => " ORDER BY f.uploaded_at ASC", 'name_asc', 'name_desc' => " ORDER BY f.uploaded_at DESC", 'size_asc' => " ORDER BY f.file_size ASC",
            'size_desc' => " ORDER BY f.file_size DESC", default => " ORDER BY f.uploaded_at DESC",
        };

        if (!empty($filters['limit']) && !$searchInMemory) {
            $sql .= " LIMIT ? OFFSET ?";
            $params[] = (int)$filters['limit'];
            $params[] = (int)($filters['offset'] ?? 0);
        }
        if ($visibleUserId !== null) {
            $sql = "WITH RECURSIVE accessible_folders(id) AS (
                        SELECT id FROM folders WHERE user_id = ?
                        UNION
                        SELECT folder_id FROM folder_shares WHERE recipient_id = ?
                        UNION
                        SELECT child.id FROM folders child INNER JOIN accessible_folders parent ON child.parent_id = parent.id
                    ) " . $sql;
            array_unshift($params, $visibleUserId, $visibleUserId);
        }
        $files = array_map(fn(array $file): array => $this->hydrateFile($file), $this->db->fetchAll($sql, $params));
        if ($searchInMemory) {
            $needle = function_exists('mb_strtolower') ? mb_strtolower((string)$filters['search'], 'UTF-8') : strtolower((string)$filters['search']);
            $files = array_values(array_filter($files, static function (array $file) use ($needle): bool {
                $name = function_exists('mb_strtolower') ? mb_strtolower((string)$file['original_name'], 'UTF-8') : strtolower((string)$file['original_name']);
                return str_contains($name, $needle);
            }));
        }
        if (in_array($sort, ['name_asc', 'name_desc'], true)) {
            usort($files, static function (array $left, array $right) use ($sort): int {
                $comparison = strnatcasecmp((string)$left['original_name'], (string)$right['original_name']);
                return $sort === 'name_desc' ? -$comparison : $comparison;
            });
        }
        if ($searchInMemory && !empty($filters['limit'])) {
            $files = array_slice($files, (int)($filters['offset'] ?? 0), (int)$filters['limit']);
        }
        return $files;
    }

    

    public function countFiles(array $filters = []): int {
        if (!empty($filters['search']) && CryptoManager::isRequired()) {
            unset($filters['limit'], $filters['offset']);
            return count($this->getFiles($filters));
        }
        $visibleUserId = array_key_exists('visible_to_user_id', $filters) ? (int)$filters['visible_to_user_id'] : null;
        $sql = "SELECT COUNT(*) as total FROM files WHERE deleted_at IS NULL";
        $params = [];
        if (!empty($filters['user_id'])) {
            $sql .= " AND user_id = ?";
            $params[] = (int)$filters['user_id'];
        }
        if (array_key_exists('folder_id', $filters)) {
            $sql .= " AND folder_id = ?";
            $params[] = (int)$filters['folder_id'];
        }
        if ($visibleUserId !== null) {
            $sql .= " AND (user_id = ? OR folder_id IN (SELECT id FROM accessible_folders))";
            $params[] = $visibleUserId;
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (original_name LIKE ? OR filename LIKE ?)";
            $search = '%' . $filters['search'] . '%';
            $params[] = $search;
            $params[] = $search;
        }
        if (!empty($filters['extension'])) {
            $sql .= " AND file_extension = ?";
            $params[] = $filters['extension'];
        }
        if ($visibleUserId !== null) {
            $sql = "WITH RECURSIVE accessible_folders(id) AS (
                        SELECT id FROM folders WHERE user_id = ?
                        UNION
                        SELECT folder_id FROM folder_shares WHERE recipient_id = ?
                        UNION
                        SELECT child.id FROM folders child INNER JOIN accessible_folders parent ON child.parent_id = parent.id
                    ) " . $sql;
            array_unshift($params, $visibleUserId, $visibleUserId);
        }
        return (int)($this->db->fetchOne($sql, $params)['total'] ?? 0);
    }

    

    public function getFileById(int $id): ?array {
        $file = $this->db->fetchOne("SELECT f.*, u.pseudo as uploader_name, u.avatar_filename as uploader_avatar_filename FROM files f LEFT JOIN users u ON f.user_id = u.id WHERE f.id = ? AND f.deleted_at IS NULL", [$id]);
        return $file === null ? null : $this->hydrateFile($file);
    }

    public function getFileByFilename(string $filename): ?array {
        $file = $this->db->fetchOne(
            "SELECT f.*, u.pseudo as uploader_name, u.avatar_filename as uploader_avatar_filename FROM files f LEFT JOIN users u ON f.user_id = u.id WHERE f.filename = ? AND f.deleted_at IS NULL",
            [basename($filename)]
        );
        return $file === null ? null : $this->hydrateFile($file);
    }

    /**
     * Vérifie qu'un enregistrement possède encore son contenu sur le disque.
     * Cette vérification ne modifie jamais ni la base ni le stockage.
     *
     * @param array<string,mixed> $file
     */
    public function isFileStored(array $file): bool {
        $uploadDirectory = realpath(UPLOAD_DIR);
        $filename = basename((string)($file['filename'] ?? ''));
        if ($uploadDirectory === false || $filename === '' || $filename === '.' || $filename === '..') {
            return false;
        }

        $base = $uploadDirectory . DIRECTORY_SEPARATOR;
        $candidate = $base . $filename;
        $realPath = realpath($candidate);
        return $realPath !== false
            && !is_link($candidate)
            && is_file($realPath)
            && str_starts_with($realPath, $base);
    }

    /**
     * Contrôle de cohérence non destructif pour l'administrateur système.
     * Les noms privés ne sont volontairement pas renvoyés.
     *
     * @return array{checked:int,missing:list<array{id:int,user_id:int,file_size:int,uploaded_at:string}>}
     */
    public function auditStorage(): array {
        $rows = $this->db->fetchAll(
            'SELECT id, user_id, filename, file_size, uploaded_at FROM files WHERE deleted_at IS NULL ORDER BY id ASC'
        );
        $missing = [];
        foreach ($rows as $row) {
            if (!$this->isFileStored($row)) {
                $missing[] = [
                    'id' => (int)$row['id'],
                    'user_id' => (int)$row['user_id'],
                    'file_size' => (int)$row['file_size'],
                    'uploaded_at' => (string)$row['uploaded_at'],
                ];
            }
        }
        return ['checked' => count($rows), 'missing' => $missing];
    }

    public function canAccessFile(array $file, ?int $userId = null, bool $isAdmin = false): bool {
        // Le rôle d'administrateur ne donne jamais accès au contenu privé.
        if ($userId === null) return false;
        if ((int)$file['user_id'] === $userId) return true;
        $folderId = (int)($file['folder_id'] ?? 0);
        $folder = $folderId > 0 ? $this->getFolderById($folderId) : null;
        return $folder !== null && $this->canAccessFolder($folder, $userId);
    }

    public function canWriteFile(array $file, int $userId, bool $isAdmin = false): bool {
        // Un administrateur n'obtient aucun droit d'écriture sur les fichiers d'autrui.
        if ((int)$file['user_id'] === $userId) return true;
        $folderId = (int)($file['folder_id'] ?? 0);
        return $folderId > 0 && $this->canWriteFolder($folderId, $userId);
    }

    

    public function removeUserFilesFromDisk(int $userId): int {
        if ($userId <= 0) throw new Exception('Utilisateur invalide');

        $files = $this->db->fetchAll(
            "SELECT filename FROM files WHERE user_id = ?",
            [$userId]
        );
        $removed = 0;
        if (!empty($files)) {
            if (!is_dir(UPLOAD_DIR)) throw new Exception('Dossier de stockage inaccessible');
            $uploadDirectory = realpath(UPLOAD_DIR);
            if ($uploadDirectory === false) throw new Exception('Dossier de stockage inaccessible');

            foreach ($files as $file) {
                $filename = basename((string)($file['filename'] ?? ''));
                if ($filename === '' || $filename === '.' || $filename === '..') {
                    throw new Exception('Nom de fichier invalide dans le stockage');
                }

                $path = $uploadDirectory . DIRECTORY_SEPARATOR . $filename;
                if (is_link($path) || is_file($path)) {
                    if (!unlink($path)) throw new Exception('Impossible de supprimer un fichier du stockage');
                    $removed++;
                } elseif (file_exists($path)) {
                    throw new Exception('Un élément inattendu bloque le nettoyage du stockage');
                }
            }
        }

        if (is_dir(UPLOAD_DIR)) {
            $uploadDirectory = realpath(UPLOAD_DIR);
            if ($uploadDirectory === false) throw new Exception('Dossier de stockage inaccessible');
            $finalizerParts = glob($uploadDirectory . DIRECTORY_SEPARATOR . '.' . $userId . '_*.part');
            if ($finalizerParts === false) throw new Exception('Impossible de vérifier les finalisations en cours');
            foreach ($finalizerParts as $partPath) {
                if (is_link($partPath)) throw new Exception('Un élément inattendu bloque le nettoyage du stockage');
                if (is_file($partPath) && !unlink($partPath)) {
                    throw new Exception('Impossible de supprimer un fichier temporaire du stockage');
                }
            }
        }

        $tempDirectory = realpath(TEMP_DIR);
        if ($tempDirectory !== false) {
            $tempPrefix = $tempDirectory . DIRECTORY_SEPARATOR . $userId . '_';
            foreach (glob($tempPrefix . '*') ?: [] as $temporaryPath) {
                if (str_ends_with($temporaryPath, '.lock')) continue;
                if (is_file($temporaryPath) && !is_link($temporaryPath) && !unlink($temporaryPath)) {
                    throw new Exception('Impossible de nettoyer les transferts temporaires du compte');
                }
            }
        }
        return $removed;
    }

    /** @return array{directory:?string,entries:list<array{original:string,staged:string}>} */
    public function stageUserFilesForDeletion(int $userId): array {
        if ($userId <= 0) throw new Exception('Utilisateur invalide');

        $files = $this->db->fetchAll('SELECT filename FROM files WHERE user_id = ?', [$userId]);
        if ($files === []) return ['directory' => null, 'entries' => []];
        if (!is_dir(UPLOAD_DIR) || is_link(UPLOAD_DIR)) throw new Exception('Dossier de stockage inaccessible');
        $uploadDirectory = realpath(UPLOAD_DIR);
        if ($uploadDirectory === false) throw new Exception('Dossier de stockage inaccessible');

        $stageDirectory = $uploadDirectory . DIRECTORY_SEPARATOR . '.account-delete-' . $userId . '-' . bin2hex(random_bytes(16));
        if (!mkdir($stageDirectory, 0700)) throw new Exception('Impossible de préparer la suppression du stockage');

        $entries = [];
        try {
            foreach ($files as $file) {
                $storedName = (string)($file['filename'] ?? '');
                $filename = basename($storedName);
                if ($filename === '' || $filename !== $storedName || $filename === '.' || $filename === '..') {
                    throw new Exception('Nom de fichier invalide dans le stockage');
                }

                $original = $uploadDirectory . DIRECTORY_SEPARATOR . $filename;
                if (is_link($original)) throw new Exception('Lien de stockage inattendu');
                if (is_file($original)) {
                    $staged = $stageDirectory . DIRECTORY_SEPARATOR . (string)count($entries);
                    if (!rename($original, $staged)) throw new Exception('Impossible de préparer la suppression du stockage');
                    $entries[] = ['original' => $original, 'staged' => $staged];
                } elseif (file_exists($original)) {
                    throw new Exception('Un élément inattendu bloque le nettoyage du stockage');
                }
            }
        } catch (Throwable $exception) {
            try {
                $this->restoreStagedUserFiles(['directory' => $stageDirectory, 'entries' => $entries]);
            } catch (Throwable) {
                error_log('CloudDrop could not restore staged account files after a failed preparation.');
            }
            throw $exception;
        }

        return ['directory' => $stageDirectory, 'entries' => $entries];
    }

    /** Restores staged files when the database deletion transaction fails. */
    public function restoreStagedUserFiles(array $stage): void {
        $directory = $stage['directory'] ?? null;
        $entries = $stage['entries'] ?? null;
        if ($directory === null && $entries === []) return;
        if (!is_string($directory) || !is_array($entries) || is_link($directory) || !is_dir($directory)) {
            throw new Exception('Stockage temporaire de suppression invalide');
        }

        foreach (array_reverse($entries) as $entry) {
            if (!is_array($entry) || !is_string($entry['original'] ?? null) || !is_string($entry['staged'] ?? null)) {
                throw new Exception('Stockage temporaire de suppression invalide');
            }
            $original = $entry['original'];
            $staged = $entry['staged'];
            if (!is_file($staged) || is_link($staged)) continue;
            if (file_exists($original) || is_link($original) || !rename($staged, $original)) {
                throw new Exception('Impossible de restaurer un fichier après une suppression interrompue');
            }
        }

        if (!rmdir($directory)) throw new Exception('Impossible de nettoyer le stockage temporaire');
    }

    /** Permanently removes staged file blobs after the account transaction commits. */
    public function purgeStagedUserFiles(array $stage): void {
        $directory = $stage['directory'] ?? null;
        $entries = $stage['entries'] ?? null;
        if ($directory === null && $entries === []) return;
        if (!is_string($directory) || !is_array($entries) || is_link($directory) || !is_dir($directory)) {
            throw new Exception('Stockage temporaire de suppression invalide');
        }

        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['staged'] ?? null)) {
                throw new Exception('Stockage temporaire de suppression invalide');
            }
            $staged = $entry['staged'];
            if (!file_exists($staged)) continue;
            if (is_link($staged) || !is_file($staged) || !unlink($staged)) {
                throw new Exception('Impossible de nettoyer un fichier du stockage temporaire');
            }
        }

        if (!rmdir($directory)) throw new Exception('Impossible de nettoyer le stockage temporaire');
    }

    public function deleteFile(int $fileId, int $userId, bool $isAdmin = false): bool {
        $file = $this->getFileById($fileId);
        if (!$file) throw new Exception('Fichier introuvable');
        if (!$this->canWriteFile($file, $userId, $isAdmin)) throw new Exception('Permission refusée');
        $uploadDirectory = realpath(UPLOAD_DIR);
        $realPath = false;
        if ($uploadDirectory !== false) {
            $filename = basename((string)$file['filename']);
            if ($filename === '' || $filename === '.' || $filename === '..') {
                throw new Exception('Nom de fichier invalide dans le stockage');
            }
            $candidatePath = $uploadDirectory . DIRECTORY_SEPARATOR . $filename;
            if (is_link($candidatePath)) {
                throw new Exception('Lien de stockage inattendu');
            }
            $realPath = realpath($candidatePath);
            if ($realPath !== false
                && (strpos($realPath, $uploadDirectory . DIRECTORY_SEPARATOR) !== 0 || !is_file($realPath))) {
                throw new Exception('Chemin de stockage invalide');
            }
        }

        $this->db->execute("UPDATE files SET deleted_at = NOW(), deleted_by = ? WHERE id = ?", [$userId, $fileId]);
        if ($realPath !== false && !unlink($realPath)) {
            throw new Exception('Impossible de supprimer le fichier du stockage');
        }
        $activityFolderId = (int)($file['folder_id'] ?? 0);
        $this->db->insert("INSERT INTO activity_log (user_id, action, details, ip_address, folder_id, created_at) VALUES (?, 'delete', ?, ?, ?, NOW())",
            [$userId, 'Fichier supprimé', clouddrop_client_ip(), $activityFolderId > 0 ? $activityFolderId : null]);
        return true;
    }

    public function renameFile(int $fileId, string $newName, int $userId, bool $isAdmin = false): bool {
        $file = $this->getFileById($fileId);
        if (!$file) throw new Exception('Fichier introuvable');
        if (!$this->canWriteFile($file, $userId, $isAdmin)) throw new Exception('Permission refusée');
        $validated = UploadPolicy::validateName(trim($newName));
        if (!$validated) throw new Exception('Nom invalide');
        $newName = $validated['name'];
        // Renaming must never downgrade a previous risk classification.
        $risk = $file['risk_level'] === 'elevated' ? 'elevated' : UploadPolicy::riskLevel($newName, $file['mime_type']);
        $encrypted = ($file['encryption_state'] ?? '') === 'encrypted';
        $this->db->execute("UPDATE files SET original_name = ?, original_name_encrypted = ?,
            risk_level = IF(risk_level = 'elevated', 'elevated', ?) WHERE id = ?", [
            $encrypted ? '[chiffré]' : $newName,
            $encrypted ? CryptoManager::encryptName($newName, 'file:' . $file['filename']) : null,
            $risk, $fileId,
        ]);
        return true;
    }

    public function moveFile(int $fileId, int $folderId, int $userId, bool $isAdmin = false): bool {
        $file = $this->getFileById($fileId);
        if (!$file) throw new Exception('Fichier introuvable');
        if (!$this->canWriteFile($file, $userId, $isAdmin)) throw new Exception('Permission refusée');
        if ($folderId < 0) throw new Exception('Dossier cible invalide');

        if ($folderId > 0 && !$this->canWriteFolder($folderId, $userId, $isAdmin)) {
            throw new Exception('Pas les droits d’écriture dans ce dossier');
        }

        $sourceFolderId = (int)($file['folder_id'] ?? 0);
        $this->db->execute("UPDATE files SET folder_id = ? WHERE id = ?", [$folderId, $fileId]);
        $activityFolderId = $sourceFolderId > 0 ? $sourceFolderId : ($folderId > 0 ? $folderId : null);
        $relatedFolderId = $sourceFolderId > 0 && $folderId > 0 && $sourceFolderId !== $folderId ? $folderId : null;
        $this->db->insert(
            "INSERT INTO activity_log (user_id, action, details, ip_address, folder_id, related_folder_id, created_at) VALUES (?, 'move', ?, ?, ?, ?, NOW())",
            [$userId, 'Fichier déplacé', clouddrop_client_ip(), $activityFolderId, $relatedFolderId]
        );
        return true;
    }

    

    public function isPreviewable(string $ext, ?string $mimeType = null): bool { return UploadPolicy::isPreviewable($ext, $mimeType); }

    public static function getPreviewType(string $ext, ?string $mimeType = null): string {
        $mime = UploadPolicy::previewMime($ext, $mimeType);
        if ($mime === null) return 'none';
        if (str_starts_with($mime, 'image/')) return 'image';
        if (str_starts_with($mime, 'video/')) return 'video';
        if (str_starts_with($mime, 'audio/')) return 'audio';
        if ($mime === 'application/pdf') return 'pdf';
        if (str_starts_with($mime, 'text/plain')) return 'text';
        return 'none';
    }

    // ── DOSSIERS ──────────────────────────────────────────────────

    public function createFolder(string $name, int $userId, int $parentId = 0, bool $isAdmin = false): int {
        $name = trim($name);
        $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
        if ($name === '' || $name === '.' || $name === '..' || $length > 255
            || preg_match('/[\\x00-\\x1F\\x7F\\/\\\\]/u', $name)) {
            throw new Exception('Nom de dossier invalide');
        }
        if ($parentId < 0) throw new Exception('Dossier parent invalide');
        if ($parentId > 0) {
            if (!$this->getFolderById($parentId)) throw new Exception('Dossier parent introuvable');
            if (!$this->canWriteFolder($parentId, $userId, $isAdmin)) {
                throw new Exception('Pas les droits d’écriture dans le dossier parent');
            }
        }
        if (!CryptoManager::isRequired()) {
            return (int)$this->db->insert("INSERT INTO folders (name, user_id, parent_id) VALUES (?, ?, ?)", [$name, $userId, $parentId]);
        }
        $id = (int)$this->db->insert("INSERT INTO folders (name, user_id, parent_id, encryption_version) VALUES ('[chiffré]', ?, ?, 1)", [$userId, $parentId]);
        try {
            $this->db->execute("UPDATE folders SET name_encrypted = ? WHERE id = ?", [CryptoManager::encryptName($name, 'folder:' . $id), $id]);
        } catch (Throwable $e) {
            $this->db->execute('DELETE FROM folders WHERE id = ?', [$id]);
            throw $e;
        }
        return $id;
    }

    public function getFolders(int $userId): array {
        return array_map(fn(array $folder): array => $this->hydrateFolder($folder), $this->db->fetchAll(
            "SELECT f.*, (SELECT COUNT(*) FROM files WHERE folder_id = f.id AND deleted_at IS NULL) AS file_count
             FROM folders f WHERE f.user_id = ? ORDER BY f.name ASC",
            [$userId]
        ));
    }

    public function getFoldersForUpload(int $userId, bool $isAdmin = false): array {
        $folders = $this->getFoldersVisibleToUser($userId);
        return array_values(array_filter($folders, static fn(array $folder): bool =>
            in_array($folder['shared_permission'] ?? '', ['owner', 'write'], true)
        ));
    }

    public function getFoldersVisibleToUser(int $userId, bool $isAdmin = false): array {
        return array_map(fn(array $folder): array => $this->hydrateFolder($folder), $this->db->fetchAll(
            "WITH RECURSIVE accessible_folders(id, permission) AS (
                SELECT id, 'owner' FROM folders WHERE user_id = ?
                UNION
                SELECT folder_id, permission FROM folder_shares WHERE recipient_id = ?
                UNION
                SELECT child.id, parent.permission
                FROM folders child INNER JOIN accessible_folders parent ON child.parent_id = parent.id
             )
             SELECT f.*, u.pseudo AS owner_name,
                    (SELECT COUNT(*) FROM files folder_file
                     WHERE folder_file.folder_id = f.id AND folder_file.deleted_at IS NULL) AS file_count,
                    CASE WHEN EXISTS (SELECT 1 FROM accessible_folders af WHERE af.id = f.id AND af.permission = 'owner') THEN 'owner'
                         WHEN EXISTS (SELECT 1 FROM accessible_folders af WHERE af.id = f.id AND af.permission = 'read') THEN 'read'
                         ELSE 'write'
                    END AS shared_permission,
                    CASE WHEN f.user_id = ? THEN 1 ELSE 0 END AS can_manage_share
             FROM folders f LEFT JOIN users u ON u.id = f.user_id
             WHERE EXISTS (SELECT 1 FROM accessible_folders af WHERE af.id = f.id)
             ORDER BY f.name ASC",
            [$userId, $userId, $userId]
        ));
    }

    public function getFolderPermission(int $folderId, int $userId): ?string {
        if ($folderId <= 0 || $userId <= 0) return null;
        $folder = $this->getFolderById($folderId);
        if (!$folder) return null;
        if ((int)$folder['user_id'] === $userId) return 'owner';

        $result = $this->db->fetchOne(
            "WITH RECURSIVE ancestors(id, parent_id, user_id) AS (
                SELECT id, parent_id, user_id FROM folders WHERE id = ?
                UNION
                SELECT parent.id, parent.parent_id, parent.user_id
                FROM folders parent INNER JOIN ancestors child ON child.parent_id = parent.id
             )
             SELECT CASE WHEN SUM(a.user_id = ?) > 0 THEN 'owner'
                         WHEN COUNT(fs.id) = 0 THEN NULL
                         WHEN SUM(fs.permission = 'read') > 0 THEN 'read'
                         ELSE 'write'
                    END AS permission
             FROM ancestors a
             LEFT JOIN folder_shares fs ON fs.folder_id = a.id AND fs.recipient_id = ?",
            [$folderId, $userId, $userId]
        );
        return $result['permission'] ?? null;
    }

    public function canWriteFolder(int $folderId, int $userId, bool $isAdmin = false): bool {
        if ($folderId <= 0 || !$this->getFolderById($folderId)) return false;
        $permission = $this->getFolderPermission($folderId, $userId);
        return in_array($permission, ['owner', 'write'], true);
    }

    public function canAccessFolder(array $folder, int $userId, bool $isAdmin = false): bool {
        if ((int)$folder['user_id'] === $userId) return true;
        return $this->getFolderPermission((int)$folder['id'], $userId) !== null;
    }

    public function getChildFolders(int $parentId, int $userId, bool $isAdmin = false): array {
        $visible = $this->getFoldersVisibleToUser($userId, $isAdmin);
        $visibleIds = array_fill_keys(array_map(static fn(array $folder): int => (int)$folder['id'], $visible), true);
        return array_values(array_filter($visible, static function (array $folder) use ($parentId, $visibleIds): bool {
            $folderParent = (int)($folder['parent_id'] ?? 0);
            if ($folderParent === $parentId) return true;
            // Une sous-arborescence partagée directement reste accessible depuis la racine.
            return $parentId === 0 && $folderParent > 0 && !isset($visibleIds[$folderParent]);
        }));
    }

    

    public function getAllFolders(): array {
        return array_map(fn(array $folder): array => $this->hydrateFolder($folder), $this->db->fetchAll(
            "SELECT f.*, u.pseudo as owner_name, (SELECT COUNT(*) FROM files WHERE folder_id = f.id AND deleted_at IS NULL) as file_count
             FROM folders f LEFT JOIN users u ON f.user_id = u.id ORDER BY u.pseudo ASC, f.name ASC"
        ));
    }

    public function getFolderById(int $id): ?array {
        $folder = $this->db->fetchOne("SELECT * FROM folders WHERE id = ?", [$id]);
        return $folder === null ? null : $this->hydrateFolder($folder);
    }

    public function deleteFolder(int $folderId, int $userId): bool {
        $folder = $this->getFolderById($folderId);
        if (!$folder || (int)$folder['user_id'] !== $userId) throw new Exception('Dossier introuvable');
        if ($this->db->fetchOne('SELECT id FROM folders WHERE parent_id = ? LIMIT 1', [$folderId])) {
            throw new Exception('Déplacez ou supprimez les sous-dossiers avant de supprimer ce dossier.');
        }
        $this->db->execute("UPDATE files SET folder_id = 0 WHERE folder_id = ?", [$folderId]);
        $this->db->execute('DELETE FROM folder_shares WHERE folder_id = ?', [$folderId]);
        $this->db->execute("DELETE FROM folders WHERE id = ?", [$folderId]);
        return true;
    }

    public function createFolderShare(int $folderId, int $ownerId, string $recipientPseudo, string $permission, bool $isAdmin = false): array {
        $folder = $this->getFolderById($folderId);
        if (!$folder || (int)$folder['user_id'] !== $ownerId) throw new Exception('Dossier introuvable');
        if (!in_array($permission, ['read', 'write'], true)) throw new Exception('Permission invalide');
        $recipientPseudo = trim($recipientPseudo);
        if ($recipientPseudo === '' || strlen($recipientPseudo) > 50) throw new Exception('Compte destinataire invalide');

        $recipient = $this->db->fetchOne('SELECT id, pseudo FROM users WHERE LOWER(pseudo) = LOWER(?)', [$recipientPseudo]);
        if (!$recipient) throw new Exception('Aucun compte CloudDrop ne correspond à ce pseudo.');
        if ((int)$recipient['id'] === (int)$folder['user_id']) throw new Exception('Vous ne pouvez pas partager le dossier avec vous-même.');

        $this->db->execute(
            "INSERT INTO folder_shares (folder_id, owner_id, recipient_id, permission, created_at, updated_at)
             VALUES (?, ?, ?, ?, NOW(), NOW())
             ON DUPLICATE KEY UPDATE owner_id = VALUES(owner_id), permission = VALUES(permission), updated_at = NOW()",
            [$folderId, (int)$folder['user_id'], (int)$recipient['id'], $permission]
        );
        return $this->db->fetchOne(
            "SELECT fs.*, f.name AS folder_name, recipient.pseudo AS recipient_name
             FROM folder_shares fs
             JOIN folders f ON f.id = fs.folder_id
             JOIN users recipient ON recipient.id = fs.recipient_id
             WHERE fs.folder_id = ? AND fs.recipient_id = ?",
            [$folderId, (int)$recipient['id']]
        ) ?? [];
    }

    public function getFolderSharesForUser(int $userId): array {
        $shares = $this->db->fetchAll(
            "SELECT fs.id, fs.folder_id, fs.owner_id, fs.recipient_id, fs.permission, fs.created_at, fs.updated_at,
                    f.name AS folder_name, f.name_encrypted AS folder_name_encrypted,
                    owner.pseudo AS owner_name, recipient.pseudo AS recipient_name
             FROM folder_shares fs
             JOIN folders f ON f.id = fs.folder_id
             JOIN users owner ON owner.id = fs.owner_id
             JOIN users recipient ON recipient.id = fs.recipient_id
             WHERE fs.owner_id = ? OR fs.recipient_id = ?
             ORDER BY fs.updated_at DESC, f.name ASC",
            [$userId, $userId]
        );
        foreach ($shares as &$share) {
            if (!empty($share['folder_name_encrypted'])) {
                $share['folder_name'] = CryptoManager::decryptName(
                    (string)$share['folder_name_encrypted'],
                    'folder:' . (int)$share['folder_id']
                );
            } elseif (CryptoManager::isRequired()) {
                throw new RuntimeException('Ce dossier doit être migré vers le stockage chiffré avant utilisation.');
            }
            unset($share['folder_name_encrypted']);
        }
        unset($share);
        return $shares;
    }

    /** @param list<string> $recipientPseudos */
    public function createFolderShares(int $folderId, int $actorId, array $recipientPseudos, string $permission, bool $isAdmin = false): int {
        $pseudos = [];
        foreach ($recipientPseudos as $pseudo) {
            if (!is_string($pseudo)) continue;
            $pseudo = trim($pseudo);
            if ($pseudo === '') continue;
            $key = function_exists('mb_strtolower') ? mb_strtolower($pseudo, 'UTF-8') : strtolower($pseudo);
            $pseudos[$key] = $pseudo;
        }
        if ($pseudos === [] || count($pseudos) > 10) throw new Exception('Sélectionnez entre 1 et 10 comptes.');

        $pdo = $this->db->getPdo();
        $pdo->beginTransaction();
        try {
            foreach ($pseudos as $pseudo) $this->createFolderShare($folderId, $actorId, $pseudo, $permission, $isAdmin);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($e instanceof PDOException) {
                error_log('CloudDrop folder share write failed: ' . $e->getMessage());
                throw new Exception('Le partage n’a pas pu être enregistré.');
            }
            throw $e;
        }
        return count($pseudos);
    }

    public function searchFolderShareCandidates(int $folderId, int $actorId, string $prefix, bool $isAdmin = false): array {
        $folder = $this->getFolderById($folderId);
        if (!$folder || (int)$folder['user_id'] !== $actorId) throw new Exception('Dossier introuvable.');
        $prefix = trim($prefix);
        $length = function_exists('mb_strlen') ? mb_strlen($prefix, 'UTF-8') : strlen($prefix);
        if ($length < 2) return [];
        $ownerId = (int)$folder['user_id'];
        return $this->db->fetchAll(
            "SELECT u.id, u.pseudo FROM users u
             WHERE u.id NOT IN (?, ?)
               AND LOWER(LEFT(u.pseudo, CHAR_LENGTH(?))) = LOWER(?)
               AND NOT EXISTS (SELECT 1 FROM folder_shares fs WHERE fs.folder_id = ? AND fs.recipient_id = u.id)
             ORDER BY u.pseudo ASC LIMIT 10",
            [$ownerId, $actorId, $prefix, $prefix, $folderId]
        );
    }

    public function getFolderSharesForFolder(int $folderId, int $actorId, bool $isAdmin = false): array {
        $folder = $this->getFolderById($folderId);
        if (!$folder || (int)$folder['user_id'] !== $actorId) throw new Exception('Dossier introuvable.');
        return $this->db->fetchAll(
            "SELECT fs.id, fs.recipient_id, fs.permission, fs.created_at, fs.updated_at, recipient.pseudo AS recipient_name
             FROM folder_shares fs JOIN users recipient ON recipient.id = fs.recipient_id
             WHERE fs.folder_id = ? ORDER BY recipient.pseudo ASC",
            [$folderId]
        );
    }

    public function updateFolderShare(int $shareId, int $actorId, string $permission, bool $isAdmin = false): bool {
        if (!in_array($permission, ['read', 'write'], true)) throw new Exception('Permission invalide');
        $share = $this->db->fetchOne('SELECT id, owner_id FROM folder_shares WHERE id = ?', [$shareId]);
        if (!$share || (int)$share['owner_id'] !== $actorId) throw new Exception('Partage introuvable');
        $this->db->execute('UPDATE folder_shares SET permission = ?, updated_at = NOW() WHERE id = ?', [$permission, $shareId]);
        return true;
    }

    public function deleteFolderShare(int $shareId, int $actorId, bool $isAdmin = false): bool {
        $share = $this->db->fetchOne('SELECT id, owner_id, recipient_id FROM folder_shares WHERE id = ?', [$shareId]);
        if (!$share || (int)$share['owner_id'] !== $actorId) throw new Exception('Partage introuvable');
        $this->db->execute('DELETE FROM folder_shares WHERE id = ?', [$shareId]);
        return true;
    }

    public function leaveFolderShare(int $shareId, int $recipientId): bool {
        $deleted = $this->db->execute(
            'DELETE FROM folder_shares WHERE id = ? AND recipient_id = ?',
            [$shareId, $recipientId]
        );
        if ($deleted < 1) throw new Exception('Partage introuvable');
        return true;
    }

    // ── PARTAGES ──

    // ── PARTAGES ──────────────────────────────────────────────────

    public function createShare(int $fileId, int $userId, int $hours = 24, bool $isAdmin = false, string $password = '', ?int $downloadLimit = null, ?string $customExpiryAt = null): array {
        $file = $this->getFileById($fileId);
        if (!$file) throw new Exception('Fichier introuvable');
        if ((int)$file['user_id'] !== $userId) throw new Exception('Permission refusée');
        if (!FileScan::clean($file)) throw new Exception('Partage indisponible. ' . FileScan::label($file));
        if (!FileScan::shareable($file)) {
            throw new Exception('Les liens de partage des fichiers signalés sont désactivés par l’administrateur.');
        }
        $this->validateShareSettings($password, $downloadLimit);

        $token = bin2hex(random_bytes(32));
        $expiresAt = $this->resolveShareExpiry($hours, $customExpiryAt);
        $passwordHash = $password === '' ? null : password_hash($password, PASSWORD_DEFAULT);
        $id = $this->db->insert(
            "INSERT INTO shares (token, file_id, user_id, expires_at, password_hash, download_limit) VALUES (?, ?, ?, ?, ?, ?)",
            [$token, $fileId, $userId, $expiresAt, $passwordHash, $downloadLimit]
        );
        return $this->db->fetchOne("SELECT * FROM shares WHERE id = ?", [$id]);
    }

    private function validateShareSettings(string $password, ?int $downloadLimit): void {
        if ($password !== '' && (strlen($password) < 8 || strlen($password) > 128)) {
            throw new Exception('Le mot de passe du lien doit faire entre 8 et 128 caractères');
        }
        if ($downloadLimit !== null && !in_array($downloadLimit, SHARE_DOWNLOAD_LIMITS, true)) {
            throw new Exception('Limite de téléchargements invalide');
        }
    }

    private function resolveShareExpiry(int $hours, ?string $customExpiryAt = null): string {
        $customExpiryAt = trim((string)$customExpiryAt);
        $timezone = new DateTimeZone(date_default_timezone_get());
        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $timezone);
        if ($customExpiryAt === '') {
            if (!in_array($hours, SHARE_DURATIONS, true)) throw new Exception('Durée de partage invalide');
            return $now->modify('+' . $hours . ' hours')->setTimezone($utc)->format('Y-m-d H:i:s');
        }

        $expiry = DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i', $customExpiryAt, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if ($expiry === false || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new Exception('Date d’expiration invalide.');
        }

        if ($expiry <= $now->modify('+5 minutes')) {
            throw new Exception('L’expiration personnalisée doit être fixée au moins 5 minutes dans le futur.');
        }
        if ($expiry > $now->modify('+' . SHARE_MAX_DURATION_HOURS . ' hours')) {
            throw new Exception('L’expiration personnalisée ne peut pas dépasser un an.');
        }
        return $expiry->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    public function updateShareSettings(int $shareId, int $userId, string $password, bool $removePassword, ?int $downloadLimit): bool {
        $this->validateShareSettings($password, $downloadLimit);
        $share = $this->db->fetchOne("SELECT id, password_hash FROM shares WHERE id = ? AND user_id = ?", [$shareId, $userId]);
        if (!$share) throw new Exception('Lien de partage introuvable');

        $passwordHash = $share['password_hash'];
        if ($removePassword) $passwordHash = null;
        elseif ($password !== '') $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        $this->db->execute(
            "UPDATE shares SET password_hash = ?, download_limit = ? WHERE id = ? AND user_id = ?",
            [$passwordHash, $downloadLimit, $shareId, $userId]
        );
        return true;
    }

    public function isSharePasswordRateLimited(int $shareId, string $ipAddress): bool {
        $attempts = $this->db->fetchOne(
            "SELECT COUNT(*) AS total FROM share_password_attempts
             WHERE share_id = ? AND ip_address = ?
               AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)",
            [$shareId, substr($ipAddress, 0, 45)]
        );
        return (int)($attempts['total'] ?? 0) >= 5;
    }

    public function recordFailedSharePasswordAttempt(int $shareId, string $ipAddress): void {
        $ipAddress = substr($ipAddress, 0, 45);
        $this->db->execute(
            "DELETE FROM share_password_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)"
        );
        $this->db->execute(
            "INSERT INTO share_password_attempts (share_id, ip_address, attempted_at) VALUES (?, ?, NOW())",
            [$shareId, $ipAddress]
        );
    }

    public function clearSharePasswordAttempts(int $shareId, string $ipAddress): void {
        $this->db->execute(
            "DELETE FROM share_password_attempts WHERE share_id = ? AND ip_address = ?",
            [$shareId, substr($ipAddress, 0, 45)]
        );
    }

    public function recordShareDownload(int $shareId, string $ipAddress, string $userAgent): bool {
        $updated = $this->db->execute(
            "UPDATE shares SET download_count = download_count + 1
             WHERE id = ? AND expires_at > NOW()
               AND (download_limit IS NULL OR download_count < download_limit)",
            [$shareId]
        );
        if ($updated !== 1) return false;

        $this->db->execute(
            "INSERT INTO share_access_log (share_id, access_type, accessed_at, ip_address, user_agent)
             VALUES (?, 'download', NOW(), ?, ?)",
            [$shareId, substr($ipAddress, 0, 45), substr($userAgent, 0, 255)]
        );
        return true;
    }

    public function recordSharePreview(int $shareId, string $ipAddress, string $userAgent): void {
        $ipAddress = substr($ipAddress, 0, 45);
        $this->db->execute(
            "INSERT INTO share_access_log (share_id, access_type, accessed_at, ip_address, user_agent)
             SELECT ?, 'preview', NOW(), ?, ?
             WHERE NOT EXISTS (
                 SELECT 1 FROM share_access_log
                 WHERE share_id = ? AND access_type = 'preview' AND ip_address = ?
                   AND accessed_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)
             )",
            [$shareId, $ipAddress, substr($userAgent, 0, 255), $shareId, $ipAddress]
        );
    }

    public function getShareAccessLogs(int $shareId, int $userId): array {
        return $this->db->fetchAll(
            "SELECT l.access_type, l.accessed_at, l.ip_address, l.user_agent
             FROM share_access_log l
             JOIN shares s ON s.id = l.share_id
             WHERE s.id = ? AND s.user_id = ?
             ORDER BY l.accessed_at DESC
             LIMIT 20",
            [$shareId, $userId]
        );
    }

    public function getUserShares(int $userId): array {
        $cryptoFields = $this->fileCryptoFields('f');
        $shares = $this->db->fetchAll(
            "SELECT s.id, s.token, s.file_id, s.expires_at, s.created_at,
                    f.original_name, {$cryptoFields}, f.filename, f.file_extension, f.file_size, f.deleted_at AS file_deleted_at,
                    s.download_limit, s.download_count, (s.password_hash IS NOT NULL) AS password_protected
             FROM shares s
             LEFT JOIN files f ON f.id = s.file_id
             WHERE s.user_id = ?
             ORDER BY s.created_at DESC",
            [$userId]
        );
        return array_map(fn(array $share): array => empty($share['file_deleted_at']) ? $this->hydrateFile($share) : $share, $shares);
    }

    public function updateShareExpiry(int $shareId, int $userId, int $hours, ?string $customExpiryAt = null): bool {
        $share = $this->db->fetchOne(
            "SELECT s.id FROM shares s
             JOIN files f ON f.id = s.file_id AND f.deleted_at IS NULL
             WHERE s.id = ? AND s.user_id = ?",
            [$shareId, $userId]
        );
        if (!$share) throw new Exception('Lien de partage introuvable');

        $expiresAt = $this->resolveShareExpiry($hours, $customExpiryAt);
        $this->db->execute("UPDATE shares SET expires_at = ? WHERE id = ? AND user_id = ?", [$expiresAt, $shareId, $userId]);
        return true;
    }

    public function deleteShare(int $shareId, int $userId): bool {
        $share = $this->db->fetchOne("SELECT id FROM shares WHERE id = ? AND user_id = ?", [$shareId, $userId]);
        if (!$share) throw new Exception('Lien de partage introuvable');
        $this->db->execute("DELETE FROM share_access_log WHERE share_id = ?", [$shareId]);
        $this->db->execute("DELETE FROM share_password_attempts WHERE share_id = ?", [$shareId]);
        $this->db->execute("DELETE FROM shares WHERE id = ? AND user_id = ?", [$shareId, $userId]);
        return true;
    }

    public function getShareByToken(string $token): ?array {
        $cryptoFields = $this->fileCryptoFields('f');
        $share = $this->db->fetchOne(
            "SELECT s.*, f.scan_status, f.original_name, {$cryptoFields}, f.filename, f.file_extension, f.file_size, f.mime_type, f.risk_level, f.sha256, u.pseudo as owner_name
             FROM shares s
             JOIN files f ON s.file_id = f.id AND f.deleted_at IS NULL
             JOIN users u ON s.user_id = u.id
             WHERE s.token = ? AND s.expires_at > NOW() AND f.scan_status = 'clean'",
            [$token]
        );
        return $share === null ? null : $this->hydrateFile($share);
    }

    public function getShareByTokenForDisplay(string $token): ?array {
        $cryptoFields = $this->fileCryptoFields('f');
        $share = $this->db->fetchOne(
            "SELECT s.*, f.scan_status, f.original_name, {$cryptoFields}, f.filename, f.file_extension, f.file_size, f.mime_type, f.risk_level, f.sha256, u.pseudo as owner_name, s.expires_at
             FROM shares s
             JOIN files f ON s.file_id = f.id AND f.deleted_at IS NULL
             JOIN users u ON s.user_id = u.id
             WHERE s.token = ?",
            [$token]
        );
        return $share === null ? null : $this->hydrateFile($share);
    }

    public function getFileShares(int $fileId): array {
        return $this->db->fetchAll("SELECT * FROM shares WHERE file_id = ? ORDER BY created_at DESC", [$fileId]);
    }

    // ── STATS ─────────────────────────────────────────────────────

    public function getGlobalStats(): array {
        $stats = $this->db->fetchOne("SELECT COUNT(*) as total_files, COALESCE(SUM(file_size), 0) as total_size, COUNT(DISTINCT user_id) as total_users FROM files WHERE deleted_at IS NULL");
        $topUploaders = $this->db->fetchAll("SELECT u.id, u.pseudo, u.avatar_filename, COUNT(f.id) as file_count, COALESCE(SUM(f.file_size), 0) as total_size FROM users u LEFT JOIN files f ON u.id = f.user_id AND f.deleted_at IS NULL GROUP BY u.id ORDER BY file_count DESC LIMIT 5");
        return [
            'total_files' => (int)$stats['total_files'], 'total_size' => (int)$stats['total_size'],
            'total_users' => (int)$stats['total_users'], 'top_uploaders' => $topUploaders,
        ];
    }

    public function getUserStorageUsage(int $userId): int {
        if ($userId <= 0) return 0;
        $result = $this->db->fetchOne(
            'SELECT COALESCE(SUM(file_size), 0) AS total_bytes FROM files WHERE user_id = ? AND deleted_at IS NULL',
            [$userId]
        );
        return max(0, (int)($result['total_bytes'] ?? 0));
    }

    public function getUserStorageQuota(int $userId): int {
        if ($userId <= 0) return max(1, (int)USER_STORAGE_QUOTA);
        $result = $this->db->fetchOne('SELECT storage_quota_bytes FROM users WHERE id = ?', [$userId]);
        $quota = $result['storage_quota_bytes'] ?? USER_STORAGE_QUOTA;
        return max(1, (int)$quota);
    }

    public function getUserStats(int $userId): array {
        $stats = $this->db->fetchOne("SELECT COUNT(*) as total_uploads, COALESCE(SUM(file_size), 0) as total_size, MIN(uploaded_at) as first_upload, MAX(uploaded_at) as last_upload FROM files WHERE user_id = ? AND deleted_at IS NULL", [$userId]);
        $byExtension = $this->db->fetchAll("SELECT file_extension, COUNT(*) as count FROM files WHERE user_id = ? AND deleted_at IS NULL GROUP BY file_extension ORDER BY count DESC", [$userId]);
        return [
            'total_uploads' => (int)($stats['total_uploads'] ?? 0), 'total_size' => (int)($stats['total_size'] ?? 0),
            'first_upload' => $stats['first_upload'] ?? null, 'last_upload' => $stats['last_upload'] ?? null,
            'by_extension' => $byExtension,
        ];
    }

    public function getRecentActivity(int $limit = 20): array {
        return $this->db->fetchAll("SELECT al.*, u.pseudo FROM activity_log al LEFT JOIN users u ON al.user_id = u.id ORDER BY al.created_at DESC LIMIT ?", [$limit]);
    }

    public function getRecentActivityForUser(int $userId, int $limit = 20): array {
        if ($userId <= 0) return [];
        $limit = max(1, min(100, $limit));
        return $this->db->fetchAll(
            "WITH RECURSIVE shared_folders(id) AS (
                SELECT fs.folder_id FROM folder_shares fs WHERE fs.owner_id = ? OR fs.recipient_id = ?
                UNION
                SELECT child.id FROM folders child INNER JOIN shared_folders parent ON child.parent_id = parent.id
             )
             SELECT al.*, u.pseudo
             FROM activity_log al
             LEFT JOIN users u ON u.id = al.user_id
             WHERE al.user_id = ?
                OR al.folder_id IN (SELECT id FROM shared_folders)
                OR al.related_folder_id IN (SELECT id FROM shared_folders)
             ORDER BY al.created_at DESC, al.id DESC
             LIMIT ?",
            [$userId, $userId, $userId, $limit]
        );
    }

    public function getAvailableExtensions(?int $userId = null, bool $isAdmin = false): array {
        $sql = "SELECT DISTINCT file_extension, COUNT(*) AS count FROM files WHERE deleted_at IS NULL";
        $params = [];
        $withAccessibleFolders = '';
        if ($userId !== null) {
            $withAccessibleFolders = "WITH RECURSIVE accessible_folders(id) AS (
                SELECT id FROM folders WHERE user_id = ?
                UNION
                SELECT folder_id FROM folder_shares WHERE recipient_id = ?
                UNION
                SELECT child.id FROM folders child INNER JOIN accessible_folders parent ON child.parent_id = parent.id
            ) ";
            $params[] = $userId;
            $params[] = $userId;
            $sql .= " AND (user_id = ? OR folder_id IN (SELECT id FROM accessible_folders))";
            $params[] = $userId;
        }
        $sql .= " GROUP BY file_extension ORDER BY count DESC";
        return $this->db->fetchAll($withAccessibleFolders . $sql, $params);
    }

    /** @param array<string,mixed> $file @return array<string,mixed> */
    private function hydrateFile(array $file): array {
        if (($file['encryption_state'] ?? '') === 'encrypted') {
            $file['original_name'] = CryptoManager::decryptName(
                isset($file['original_name_encrypted']) ? (string)$file['original_name_encrypted'] : null,
                'file:' . (string)$file['filename']
            );
        } elseif (CryptoManager::isRequired()) {
            throw new RuntimeException('Ce fichier doit être migré vers le stockage chiffré avant utilisation.');
        }
        $file['storage_available'] = $this->isFileStored($file) && (FileScan::clean($file)
            || FileScan::ownerOnly($file, (int)($_SESSION['user_id'] ?? 0)));
        return $file;
    }

    /** @param array<string,mixed> $folder @return array<string,mixed> */
    private function hydrateFolder(array $folder): array {
        if (!empty($folder['name_encrypted'])) {
            $folder['name'] = CryptoManager::decryptName((string)$folder['name_encrypted'], 'folder:' . (int)$folder['id']);
        } elseif (CryptoManager::isRequired()) {
            throw new RuntimeException('Ce dossier doit être migré vers le stockage chiffré avant utilisation.');
        }
        return $folder;
    }

    /**
     * La migration de chiffrement est volontairement indépendante du déploiement.
     * Ce sélecteur évite de mettre les liens existants hors service entre les deux.
     */
    private function fileCryptoFields(string $alias): string {
        if ($this->hasFileCryptoColumns()) {
            return "{$alias}.original_name_encrypted, {$alias}.encryption_state, {$alias}.encrypted_dek, {$alias}.encryption_version, {$alias}.encryption_block_size, {$alias}.plain_sha256";
        }
        return "NULL AS original_name_encrypted, 'legacy' AS encryption_state, NULL AS encrypted_dek, NULL AS encryption_version, NULL AS encryption_block_size, NULL AS plain_sha256";
    }

    private function hasFileCryptoColumns(): bool {
        if ($this->fileCryptoColumnsAvailable !== null) return $this->fileCryptoColumnsAvailable;
        try {
            $result = $this->db->fetchOne(
                "SELECT COUNT(*) AS column_count FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = 'files'
                 AND column_name IN ('original_name_encrypted', 'encryption_state', 'encryption_version', 'encryption_block_size', 'encrypted_dek', 'plain_sha256')"
            );
            return $this->fileCryptoColumnsAvailable = (int)($result['column_count'] ?? 0) === 6;
        } catch (Throwable) {
            // Une base restrictive reste utilisable en mode historique jusqu'à la migration.
            return $this->fileCryptoColumnsAvailable = false;
        }
    }

    // ── HELPERS ───────────────────────────────────────────────────

    public static function formatBytes(int $bytes): string {
        $units = ['o', 'Ko', 'Mo', 'Go', 'To'];
        $bytes = max($bytes, 0);
        $pow = $bytes > 0 ? floor(log($bytes, 1024)) : 0;
        $pow = min($pow, count($units) - 1);
        return round($bytes / pow(1024, $pow), 2) . ' ' . $units[$pow];
    }


    /** @return array<string,array{class:string,color:string}> */
    public static function getFileIconMap(): array
    {
        return [
        'pdf' => ['class' => 'bi bi-file-earmark-pdf-fill', 'color' => '#ef4444'],
        'doc' => ['class' => 'bi bi-file-earmark-word-fill', 'color' => '#2563eb'],
        'docx' => ['class' => 'bi bi-file-earmark-word-fill', 'color' => '#2563eb'],
        'txt' => ['class' => 'bi bi-file-earmark-text-fill', 'color' => '#64748b'],
        'rtf' => ['class' => 'bi bi-file-earmark-text-fill', 'color' => '#64748b'],
        'odt' => ['class' => 'bi bi-file-earmark-word-fill', 'color' => '#2563eb'],
        'xls' => ['class' => 'bi bi-file-earmark-excel-fill', 'color' => '#16a34a'],
        'xlsx' => ['class' => 'bi bi-file-earmark-excel-fill', 'color' => '#16a34a'],
        'csv' => ['class' => 'bi bi-file-earmark-spreadsheet-fill', 'color' => '#16a34a'],
        'ods' => ['class' => 'bi bi-file-earmark-excel-fill', 'color' => '#16a34a'],
        'ppt' => ['class' => 'bi bi-file-earmark-ppt-fill', 'color' => '#ea580c'],
        'pptx' => ['class' => 'bi bi-file-earmark-ppt-fill', 'color' => '#ea580c'],
        'jpg' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'jpeg' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'png' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'gif' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'bmp' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'svg' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'webp' => ['class' => 'bi bi-file-earmark-image-fill', 'color' => '#8b5cf6'],
        'mp3' => ['class' => 'bi bi-file-earmark-music-fill', 'color' => '#ec4899'],
        'wav' => ['class' => 'bi bi-file-earmark-music-fill', 'color' => '#ec4899'],
        'flac' => ['class' => 'bi bi-file-earmark-music-fill', 'color' => '#ec4899'],
        'mp4' => ['class' => 'bi bi-file-earmark-play-fill', 'color' => '#0ea5e9'],
        'avi' => ['class' => 'bi bi-file-earmark-play-fill', 'color' => '#0ea5e9'],
        'mkv' => ['class' => 'bi bi-file-earmark-play-fill', 'color' => '#0ea5e9'],
        'mov' => ['class' => 'bi bi-file-earmark-play-fill', 'color' => '#0ea5e9'],
        'webm' => ['class' => 'bi bi-file-earmark-play-fill', 'color' => '#0ea5e9'],
        'zip' => ['class' => 'bi bi-file-earmark-zip-fill', 'color' => '#d97706'],
        'rar' => ['class' => 'bi bi-file-earmark-zip-fill', 'color' => '#d97706'],
        '7z' => ['class' => 'bi bi-file-earmark-zip-fill', 'color' => '#d97706'],
        'tar' => ['class' => 'bi bi-file-earmark-zip-fill', 'color' => '#d97706'],
        'gz' => ['class' => 'bi bi-file-earmark-zip-fill', 'color' => '#d97706'],
        'json' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'xml' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'html' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'css' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'js' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'py' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'java' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'c' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'cpp' => ['class' => 'bi bi-file-earmark-code-fill', 'color' => '#059669'],
        'md' => ['class' => 'bi bi-file-earmark-text-fill', 'color' => '#64748b'],
        ];
    }

    /** @return array<string,string> */
    public static function getFileIconClasses(): array
    {
        return array_map(static fn(array $icon): string => $icon['class'], self::getFileIconMap());
    }

    public static function getFileIcon(string $extension): string
    {
        $icons = self::getFileIconMap();
        $icon = $icons[strtolower($extension)] ?? ['class' => 'bi bi-file-earmark-fill', 'color' => '#64748b'];
        return '<i class="' . $icon['class'] . '" style="color:' . $icon['color'] . '"></i>';
    }

}
