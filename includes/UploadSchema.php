<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/Database.php';

/** Verifies the database columns used by encrypted file uploads. */
final class UploadSchema
{
    private const REQUIRED_COLUMNS = [
        'files' => [
            'id', 'filename', 'original_name', 'original_name_encrypted', 'user_id', 'file_size',
            'file_extension', 'mime_type', 'risk_level', 'sha256', 'ip_address', 'folder_id', 'uploaded_at', 'deleted_at',
            'deleted_by', 'encryption_state', 'encryption_version', 'encryption_block_size',
            'encrypted_dek', 'plain_sha256',
        ],
        'users' => ['id', 'pseudo', 'role', 'is_banned', 'banned_until', 'ban_reason', 'avatar_filename', 'storage_quota_bytes'],
        'folders' => ['id', 'user_id', 'parent_id', 'name', 'name_encrypted', 'encryption_version'],
        'folder_shares' => ['folder_id', 'owner_id', 'recipient_id', 'permission'],
        'activity_log' => ['user_id', 'action', 'details', 'ip_address', 'folder_id', 'related_folder_id', 'created_at'],
    ];

    /** @return list<string> */
    public static function missingColumns(): array
    {
        $tables = array_keys(self::REQUIRED_COLUMNS);
        $placeholders = implode(', ', array_fill(0, count($tables), '?'));
        $rows = Database::getInstance()->fetchAll(
            'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')',
            $tables
        );
        $present = [];
        foreach ($rows as $row) $present[(string)$row['TABLE_NAME']][(string)$row['COLUMN_NAME']] = true;
        $missing = [];
        foreach (self::REQUIRED_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (!isset($present[$table][$column])) $missing[] = $table . '.' . $column;
            }
        }
        return $missing;
    }

    public static function assertReady(): void
    {
        $missing = self::missingColumns();
        if ($missing === []) return;

        $migrations = [];
        foreach ($missing as $tableColumn) {
            $migration = match ($tableColumn) {
                'files.mime_type' => 'config/migrations/20261207_upload_mime_type.sql',
                'files.risk_level', 'files.sha256' => 'config/migrations/20261215_upload_risk_sha.sql',
                'files.original_name_encrypted', 'files.encryption_state', 'files.encryption_version', 'files.encryption_block_size', 'files.encrypted_dek', 'files.plain_sha256',
                'folders.name_encrypted', 'folders.encryption_version', 'users.role', 'users.is_banned', 'users.banned_until', 'users.ban_reason'
                    => 'config/migrations/20261202_encryption_roles.sql',
                'users.avatar_filename' => 'config/migrations/20261203_profile_avatar.sql',
                'users.storage_quota_bytes' => 'config/migrations/20261208_user_storage_quota.sql',
                'activity_log.folder_id', 'activity_log.related_folder_id' => 'config/migrations/20261208_activity_folder_scope.sql',
                'folder_shares.folder_id', 'folder_shares.owner_id', 'folder_shares.recipient_id', 'folder_shares.permission'
                    => 'config/migrations/20261201_folder_shares_superadmin.sql',
                default => 'config/schema.sql',
            };
            $migrations[$migration] = true;
        }
        throw new RuntimeException(
            'Schéma de base CloudDrop incomplet. Colonnes manquantes : ' . implode(', ', $missing)
            . '. Appliquez : ' . implode(', ', array_keys($migrations))
        );
    }
}
