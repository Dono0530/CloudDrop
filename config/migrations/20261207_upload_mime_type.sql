-- MariaDB : la valeur par défaut conserve des réponses sûres pour les anciens fichiers.
ALTER TABLE files
    ADD COLUMN IF NOT EXISTS mime_type VARCHAR(127) NOT NULL DEFAULT 'application/octet-stream' AFTER file_extension;
