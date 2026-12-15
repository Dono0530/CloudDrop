<?php
declare(strict_types=1);

/** Permanently removes a non-super-admin account and its private data. */
final class AccountDeletion
{
    public const CONFIRMATION_PHRASE = 'SUPPRIMER MON COMPTE';

    public static function delete(int $userId): void
    {
        if ($userId <= 0) throw new InvalidArgumentException('Compte CloudDrop invalide.');
        $db = Database::getInstance();
        $target = $db->fetchOne(
            'SELECT id, pseudo, role, is_banned, banned_until, ban_reason, avatar_filename FROM users WHERE id = ? LIMIT 1',
            [$userId]
        );
        if ($target === null) throw new RuntimeException('Ce compte n’existe plus.');
        if ($target['role'] === 'super_admin' || strcasecmp((string)$target['pseudo'], 'Dono0530') === 0) {
            throw new RuntimeException('Le compte super-administrateur principal est protégé.');
        }

        $locks = DatabaseAdvisoryLock::acquire(['account-delete:user:' . $userId], 5);
        if ($locks === null) throw new RuntimeException('Une action est déjà en cours sur ce compte. Réessayez.');

        $uploadLocks = [];
        $fileManager = new FileManager();
        $stagedFiles = null;
        $suspended = false;
        $committed = false;
        $fileRestoreFailed = false;
        $pdo = $db->getPdo();
        try {
            // Block new requests while the filesystem and dependent rows are being removed.
            $db->execute(
                'UPDATE users SET is_banned = 1, banned_until = NULL, ban_reason = ? WHERE id = ?',
                ['Suppression du compte en cours', $userId]
            );
            $suspended = true;

            $uploadLocks = self::lockUserUploads($userId);
            $stagedFiles = $fileManager->stageUserFilesForDeletion($userId);

            $pdo->beginTransaction();
            $db->execute(
                'DELETE FROM share_access_log WHERE share_id IN (
                    SELECT id FROM shares WHERE user_id = ? OR file_id IN (SELECT id FROM files WHERE user_id = ?)
                )',
                [$userId, $userId]
            );
            $db->execute(
                'DELETE FROM share_password_attempts WHERE share_id IN (
                    SELECT id FROM shares WHERE user_id = ? OR file_id IN (SELECT id FROM files WHERE user_id = ?)
                )',
                [$userId, $userId]
            );
            $db->execute(
                'DELETE FROM shares WHERE user_id = ? OR file_id IN (SELECT id FROM files WHERE user_id = ?)',
                [$userId, $userId]
            );
            $db->execute('DELETE FROM folder_shares WHERE owner_id = ? OR recipient_id = ?', [$userId, $userId]);

            // Keep collaborators' own folders and files when their parent belonged to this account.
            $db->execute(
                'UPDATE folders AS child
                 JOIN folders AS parent ON child.parent_id = parent.id
                 SET child.parent_id = 0 WHERE parent.user_id = ?',
                [$userId]
            );
            $db->execute(
                'UPDATE files SET folder_id = 0 WHERE user_id <> ? AND folder_id IN (SELECT id FROM folders WHERE user_id = ?)',
                [$userId, $userId]
            );
            $db->execute(
                'UPDATE activity_log SET folder_id = NULL WHERE folder_id IN (SELECT id FROM folders WHERE user_id = ?)',
                [$userId]
            );
            $db->execute(
                'UPDATE activity_log SET related_folder_id = NULL WHERE related_folder_id IN (SELECT id FROM folders WHERE user_id = ?)',
                [$userId]
            );

            $db->execute('DELETE FROM files WHERE user_id = ?', [$userId]);
            $db->execute('DELETE FROM folders WHERE user_id = ?', [$userId]);
            $db->execute('DELETE FROM activity_log WHERE user_id = ?', [$userId]);
            $db->execute(
                'DELETE FROM login_attempts WHERE username = ? OR username = ?',
                [(string)$target['pseudo'], 'reauth:' . $userId]
            );
            if ($db->execute('DELETE FROM users WHERE id = ?', [$userId]) !== 1) {
                throw new RuntimeException('La suppression du compte n’a pas abouti.');
            }
            $pdo->commit();
            $committed = true;

            try {
                $fileManager->removeUserFilesFromDisk($userId);
            } catch (Throwable) {
                error_log('CloudDrop account deletion left temporary upload data for private cleanup.');
            }
            try {
                $fileManager->purgeStagedUserFiles($stagedFiles);
            } catch (Throwable) {
                error_log('CloudDrop account deletion left staged file data for private cleanup.');
            }
            if (Avatar::validFilename(is_string($target['avatar_filename'] ?? null) ? $target['avatar_filename'] : null)) {
                Avatar::delete((string)$target['avatar_filename']);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($stagedFiles !== null && !$committed) {
                try {
                    $fileManager->restoreStagedUserFiles($stagedFiles);
                } catch (Throwable) {
                    $fileRestoreFailed = true;
                    error_log('CloudDrop account deletion could not restore staged user files.');
                }
            }
            if ($suspended && !$committed) {
                if (!$fileRestoreFailed) {
                    try {
                        $db->execute(
                            'UPDATE users SET is_banned = ?, banned_until = ?, ban_reason = ? WHERE id = ?',
                            [$target['is_banned'], $target['banned_until'], $target['ban_reason'], $userId]
                        );
                    } catch (Throwable) {
                        error_log('CloudDrop account deletion could not restore account access.');
                    }
                } else {
                    error_log('CloudDrop left the account suspended because file restoration failed.');
                }
            }
            throw $exception;
        } finally {
            self::releaseUploadLocks($uploadLocks);
            DatabaseAdvisoryLock::release($locks);
        }
    }

    /** @return list<resource> */
    private static function lockUserUploads(int $userId): array
    {
        UploadStorage::ensureDirectories();
        $held = [];
        try {
            $dummyPaths = UploadStorage::paths($userId, str_repeat('0', 32));
            self::acquireUploadLock($held, $dummyPaths['user_lock']);

            $slotCount = max(1, UPLOAD_CONCURRENT_LIMIT * UPLOAD_CHUNK_CONCURRENCY);
            for ($slot = 0; $slot < $slotCount; $slot++) {
                self::acquireUploadLock($held, UploadStorage::userChunkSlotLockPath($userId, $slot));
            }

            $metaPaths = glob(rtrim(TEMP_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $userId . '_*.meta');
            if ($metaPaths === false) throw new RuntimeException('Impossible de vérifier les transferts en cours.');
            foreach ($metaPaths as $metaPath) {
                if (is_link($metaPath)) throw new RuntimeException('Un transfert temporaire est invalide.');
                if (!preg_match('/^' . preg_quote((string)$userId, '/') . '_([a-f0-9]{32,64})\.meta$/D', basename($metaPath), $matches)) continue;
                $paths = UploadStorage::paths($userId, $matches[1]);
                self::acquireUploadLock($held, $paths['lock']);
            }
            return $held;
        } catch (Throwable $exception) {
            self::releaseUploadLocks($held);
            if ($exception instanceof RuntimeException && str_contains($exception->getMessage(), 'transfert')) throw $exception;
            throw new RuntimeException('Un transfert est en cours. Attendez sa fin ou annulez-le avant de supprimer votre compte.');
        }
    }

    /** @param list<resource> $held */
    private static function acquireUploadLock(array &$held, string $path): void
    {
        $handle = UploadStorage::lock($path, true);
        if ($handle === false) {
            throw new RuntimeException('Un transfert est en cours. Attendez sa fin ou annulez-le avant de supprimer votre compte.');
        }
        $held[] = $handle;
    }

    /** @param list<resource> $held */
    private static function releaseUploadLocks(array $held): void
    {
        foreach (array_reverse($held) as $handle) {
            if (!is_resource($handle)) continue;
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
