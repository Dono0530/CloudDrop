-- Alerte de risque et empreinte du contenu clair; réexécutable sans effet secondaire.
SET @db_name = DATABASE();
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'risk_level') = 0,
    "ALTER TABLE files ADD COLUMN risk_level ENUM('normal', 'elevated') NOT NULL DEFAULT 'normal' AFTER mime_type",
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'sha256') = 0,
    'ALTER TABLE files ADD COLUMN sha256 CHAR(64) DEFAULT NULL AFTER risk_level',
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;

UPDATE files SET risk_level = 'elevated'
WHERE LOWER(file_extension) REGEXP '^(exe|msi|msix|appx|msu|msp|apk|aab|ipa|app|dmg|pkg|deb|rpm|appimage|run|bin|jar|war|ear|com|scr|dll|so|dylib|sys|drv|ocx|elf|bat|cmd|sh|bash|zsh|fish|ps1|psm1|vbs|vbe|wsf|wsh|hta|php|php3|php4|php5|php7|php8|phtml|pht|phtm|phar|cgi|fcgi|asp|aspx|jsp|jspx|js|mjs|cjs|jsx|ts|tsx|py|pyw|pyc|pyo|rb|rake|pl|pm|perl|lua|r|dart|sql|reg|desktop|lnk|url|webloc|scf|doc|dot|xls|xlt|xla|xll|xlsb|xlam|ppt|pot|pps|ppa|ppam|docm|xlsm|pptm|dotm|xltm|potm|zip|rar|7z|tar|tgz|gz|bz2|xz|zst|lz|lz4|br|cab|iso|arj|ace|lzh|z|torrent|whl|egg|xpi|crx|vsix|wasm|swf|img|vhd|vhdx|html|htm|xhtml|svg|svgz|xml|xsl|xslt|mht|mhtml|htaccess)$';

SET @has_plain_sha = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'files' AND COLUMN_NAME = 'plain_sha256');
SET @sql = IF(@has_plain_sha > 0,
    "UPDATE files SET sha256 = plain_sha256 WHERE sha256 IS NULL AND plain_sha256 REGEXP '^[a-f0-9]{64}$'",
    'SELECT 1'
);
PREPARE clouddrop_stmt FROM @sql; EXECUTE clouddrop_stmt; DEALLOCATE PREPARE clouddrop_stmt;
