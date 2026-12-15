<?php
declare(strict_types=1);

/**
 * Chiffrement applicatif des fichiers CloudDrop.
 *
 * Le format CDENC02 chiffre chaque bloc indépendamment avec AES-256-GCM. Il
 * permet donc de déchiffrer une plage demandée par un lecteur vidéo sans
 * charger le fichier entier en mémoire. La clé de données (DEK) est propre à
 * chaque fichier et chiffrée par la clé maître hors webroot.
 */
final class CryptoManager
{
    private const MAGIC = "CDENC02\0";
    private const VERSION = 1;
    private const HEADER_SIZE = 32;
    private const TAG_SIZE = 16;
    private static ?string $masterKey = null;

    public static function isRequired(): bool
    {
        return ENCRYPTION_REQUIRED === true;
    }

    /** Vérification explicite au démarrage : aucun repli silencieux vers le clair. */
    public static function assertReady(): void
    {
        self::masterKey();
    }

    /** @return array{dek:string,wrapped_dek:string} */
    public static function newDataKey(string $context): array
    {
        $dek = random_bytes(32);
        return ['dek' => $dek, 'wrapped_dek' => self::wrapDataKey($dek, $context)];
    }

    public static function wrapDataKey(string $dek, string $context): string
    {
        if (strlen($dek) !== 32) throw new RuntimeException('Clé de données invalide.');
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($dek, 'aes-256-gcm', self::masterKey(), OPENSSL_RAW_DATA, $nonce, $tag, self::aad('dek', $context), self::TAG_SIZE);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_SIZE) throw new RuntimeException('Impossible de protéger la clé du fichier.');
        return self::base64UrlEncode($nonce . $tag . $ciphertext);
    }

    public static function unwrapDataKey(string $wrapped, string $context): string
    {
        $payload = self::base64UrlDecode($wrapped);
        if ($payload === null || strlen($payload) !== 12 + self::TAG_SIZE + 32) throw new RuntimeException('Clé de fichier chiffrée invalide.');
        $plain = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', self::masterKey(), OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, self::TAG_SIZE), self::aad('dek', $context));
        if (!is_string($plain) || strlen($plain) !== 32) throw new RuntimeException('Impossible de déchiffrer la clé du fichier.');
        return $plain;
    }

    public static function encryptName(string $value, string $context): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($value, 'aes-256-gcm', self::masterKey(), OPENSSL_RAW_DATA, $nonce, $tag, self::aad('name', $context), self::TAG_SIZE);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_SIZE) throw new RuntimeException('Impossible de chiffrer le nom.');
        return self::base64UrlEncode($nonce . $tag . $ciphertext);
    }

    /** Chiffre un chunk temporaire qui ne doit jamais être écrit en clair sur disque. */
    public static function encryptTemporaryChunk(string $plain, string $dek, string $context, int $index): string
    {
        if (strlen($dek) !== 32 || $index < 0) throw new RuntimeException('Chunk temporaire invalide.');
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, $nonce, $tag, self::aad('upload', $context . ':' . $index), self::TAG_SIZE);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_SIZE) throw new RuntimeException('Chiffrement du chunk impossible.');
        return "CDTMP01\0" . $nonce . $tag . $ciphertext;
    }

    public static function decryptTemporaryChunk(string $record, string $dek, string $context, int $index, int $expectedLength): string
    {
        if (strlen($record) !== 36 + $expectedLength || substr($record, 0, 8) !== "CDTMP01\0") {
            throw new RuntimeException('Chunk temporaire chiffré invalide.');
        }
        $plain = openssl_decrypt(substr($record, 36), 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, substr($record, 8, 12), substr($record, 20, self::TAG_SIZE), self::aad('upload', $context . ':' . $index));
        if (!is_string($plain) || strlen($plain) !== $expectedLength) throw new RuntimeException('Intégrité du chunk temporaire invalide.');
        return $plain;
    }

    /** Chiffre un morceau temporaire en blocs bornés, sans garder le morceau complet en mémoire. */
    public static function encryptTemporaryChunkStream($input, $output, string $dek, string $context, int $index, int $expectedLength, int $blockSize = 65536, ?string &$sample = null): string
    {
        self::assertCryptoSupport();
        self::assertBlockSize($blockSize);
        if (!is_resource($input) || !is_resource($output) || strlen($dek) !== 32 || $index < 0 || $expectedLength < 1) {
            throw new RuntimeException('Paramètres de chunk temporaire invalides.');
        }
        self::writeAll($output, "CDTMP02\0" . pack('N', $blockSize) . self::u64($expectedLength));
        $hash = hash_init('sha256');
        $sample ??= '';
        $remaining = $expectedLength;
        $blockIndex = 0;
        while ($remaining > 0) {
            $plain = self::readExact($input, min($blockSize, $remaining));
            hash_update($hash, $plain);
            if (strlen($sample) < 1048576) $sample .= substr($plain, 0, 1048576 - strlen($sample));
            $nonce = random_bytes(12);
            $tag = '';
            $ciphertext = openssl_encrypt(
                $plain,
                'aes-256-gcm',
                $dek,
                OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                self::aad('upload', $context . ':' . $index . ':' . $blockIndex),
                self::TAG_SIZE
            );
            if (!is_string($ciphertext) || strlen($tag) !== self::TAG_SIZE) {
                throw new RuntimeException('Chiffrement du chunk temporaire impossible.');
            }
            self::writeAll($output, $nonce . $tag . $ciphertext);
            $remaining -= strlen($plain);
            $blockIndex++;
        }
        if (fread($input, 1) !== '') throw new RuntimeException('Le chunk reçu est plus long que prévu.');
        return hash_final($hash);
    }

    /** Déchiffre un morceau temporaire CDTMP02 en flux et vérifie son SHA-256. */
    public static function decryptTemporaryChunkStream($input, $output, string $dek, string $context, int $index, int $expectedLength, ?HashContext $wholeHash = null, ?string &$sample = null): string
    {
        self::assertCryptoSupport();
        if (!is_resource($input) || (!is_resource($output) && !($output instanceof EncryptedFileWriter))
            || strlen($dek) !== 32 || $index < 0 || $expectedLength < 1) {
            throw new RuntimeException('Paramètres de chunk temporaire invalides.');
        }
        $magic = self::readExact($input, 8);
        $header = self::readExact($input, 12);
        $blockSize = unpack('N', substr($header, 0, 4))[1] ?? 0;
        $plainSize = self::u64Read(substr($header, 4, 8));
        self::assertBlockSize((int)$blockSize);
        if ($magic !== "CDTMP02\0" || $plainSize !== $expectedLength) throw new RuntimeException('Chunk temporaire chiffré invalide.');

        $hash = hash_init('sha256');
        $sample ??= '';
        $remaining = $expectedLength;
        $blockIndex = 0;
        while ($remaining > 0) {
            $plainLength = min((int)$blockSize, $remaining);
            $nonce = self::readExact($input, 12);
            $tag = self::readExact($input, self::TAG_SIZE);
            $ciphertext = self::readExact($input, $plainLength);
            $plain = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                $dek,
                OPENSSL_RAW_DATA,
                $nonce,
                $tag,
                self::aad('upload', $context . ':' . $index . ':' . $blockIndex)
            );
            if (!is_string($plain) || strlen($plain) !== $plainLength) {
                throw new RuntimeException('Intégrité du chunk temporaire invalide.');
            }
            hash_update($hash, $plain);
            if ($wholeHash !== null) hash_update($wholeHash, $plain);
            if (strlen($sample) < 1048576) $sample .= substr($plain, 0, 1048576 - strlen($sample));
            if ($output instanceof EncryptedFileWriter) $output->write($plain);
            else self::writeAll($output, $plain);
            $remaining -= $plainLength;
            $blockIndex++;
        }
        if (fread($input, 1) !== '') throw new RuntimeException('Données supplémentaires dans le chunk temporaire.');
        return hash_final($hash);
    }

    public static function createWriter(string $destinationPath, string $dek, int $plainSize, ?int $blockSize = null): EncryptedFileWriter
    {
        self::assertCryptoSupport();
        $blockSize ??= ENCRYPTION_BLOCK_SIZE;
        self::assertBlockSize($blockSize);
        if (strlen($dek) !== 32 || $plainSize < 1) throw new RuntimeException('Paramètres de chiffrement invalides.');
        return new EncryptedFileWriter($destinationPath, $dek, self::buildHeader($blockSize, $plainSize, random_bytes(4)), $blockSize, $plainSize);
    }

    public static function encryptBlock(string $plain, string $dek, string $header, int $index): string
    {
        $tag = '';
        $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, self::nonce($header, $index), $tag, $header . self::u64($index), self::TAG_SIZE);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_SIZE) throw new RuntimeException('Chiffrement de bloc impossible.');
        return $ciphertext . $tag;
    }

    public static function decryptName(?string $ciphertext, string $context): string
    {
        $payload = is_string($ciphertext) ? self::base64UrlDecode($ciphertext) : null;
        if ($payload === null || strlen($payload) < 29) throw new RuntimeException('Nom chiffré invalide.');
        $plain = openssl_decrypt(substr($payload, 28), 'aes-256-gcm', self::masterKey(), OPENSSL_RAW_DATA, substr($payload, 0, 12), substr($payload, 12, self::TAG_SIZE), self::aad('name', $context));
        if (!is_string($plain)) throw new RuntimeException('Impossible de déchiffrer le nom.');
        return $plain;
    }

    /** @return array{plain_size:int,sha256:string,block_size:int} */
    public static function encryptFile(string $sourcePath, string $destinationPath, string $dek, ?int $blockSize = null, ?callable $onProgress = null): array
    {
        self::assertCryptoSupport();
        if (strlen($dek) !== 32 || !is_file($sourcePath) || is_link($sourcePath)) throw new RuntimeException('Source de chiffrement invalide.');
        $blockSize ??= ENCRYPTION_BLOCK_SIZE;
        self::assertBlockSize($blockSize);
        $input = fopen($sourcePath, 'rb');
        $output = @fopen($destinationPath, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) fclose($input);
            if (is_resource($output)) fclose($output);
            throw new RuntimeException('Impossible de préparer le chiffrement du fichier.');
        }

        $plainSize = filesize($sourcePath);
        if ($plainSize === false || $plainSize < 0) {
            fclose($input); fclose($output); @unlink($destinationPath);
            throw new RuntimeException('Taille de fichier invalide.');
        }
        $header = self::buildHeader($blockSize, $plainSize, random_bytes(4));
        try {
            self::writeAll($output, $header);
            $hash = hash_init('sha256');
            $index = 0;
            while (!feof($input)) {
                $plain = fread($input, $blockSize);
                if ($plain === false) throw new RuntimeException('Lecture du fichier impossible.');
                if ($plain === '') continue;
                hash_update($hash, $plain);
                self::writeAll($output, self::encryptBlock($plain, $dek, $header, $index));
                $index++;
                if ($onProgress !== null) $onProgress(min((int)$plainSize, $index * $blockSize), (int)$plainSize);
            }
            if (!fflush($output)) throw new RuntimeException('Synchronisation du fichier chiffré impossible.');
            if (function_exists('fsync') && !@fsync($output)) throw new RuntimeException('Synchronisation durable du fichier chiffré impossible.');
            return ['plain_size' => (int)$plainSize, 'sha256' => hash_final($hash), 'block_size' => $blockSize];
        } catch (Throwable $e) {
            @unlink($destinationPath);
            throw $e;
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /** Déchiffre une plage inclusive vers la sortie sans charger le fichier en mémoire. */
    public static function streamRange(string $path, string $wrappedDek, string $context, int $start, int $end, $output): int
    {
        [$header, $blockSize, $plainSize] = self::readHeader($path);
        if ($start < 0 || $end < $start || $end >= $plainSize) throw new RuntimeException('Plage de téléchargement invalide.');
        $dek = self::unwrapDataKey($wrappedDek, $context);
        $input = fopen($path, 'rb');
        if ($input === false) throw new RuntimeException('Fichier chiffré inaccessible.');
        try {
            $firstBlock = intdiv($start, $blockSize);
            $lastBlock = intdiv($end, $blockSize);
            $written = 0;
            for ($index = $firstBlock; $index <= $lastBlock; $index++) {
                $blockPlainLength = min($blockSize, $plainSize - ($index * $blockSize));
                $offset = self::HEADER_SIZE + ($index * ($blockSize + self::TAG_SIZE));
                if (fseek($input, $offset, SEEK_SET) !== 0) throw new RuntimeException('Position de lecture chiffrée invalide.');
                $record = self::readExact($input, $blockPlainLength + self::TAG_SIZE);
                $ciphertext = substr($record, 0, $blockPlainLength);
                $tag = substr($record, $blockPlainLength, self::TAG_SIZE);
                $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $dek, OPENSSL_RAW_DATA, self::nonce($header, $index), $tag, $header . self::u64($index));
                if (!is_string($plain) || strlen($plain) !== $blockPlainLength) throw new RuntimeException('Intégrité du fichier chiffré invalide.');
                $from = $index === $firstBlock ? $start % $blockSize : 0;
                $to = $index === $lastBlock ? ($end % $blockSize) + 1 : $blockPlainLength;
                $slice = substr($plain, $from, $to - $from);
                self::writeAll($output, $slice);
                $written += strlen($slice);
            }
            return $written;
        } finally {
            fclose($input);
        }
    }

    /** @return array{0:string,1:int,2:int} */
    public static function readHeader(string $path): array
    {
        self::assertCryptoSupport();
        $input = fopen($path, 'rb');
        if ($input === false) throw new RuntimeException('Fichier chiffré inaccessible.');
        try {
            $header = self::readExact($input, self::HEADER_SIZE);
        } finally {
            fclose($input);
        }
        if (substr($header, 0, 8) !== self::MAGIC || ord($header[8]) !== self::VERSION || ord($header[9]) !== 1) {
            throw new RuntimeException('Format de fichier chiffré inconnu.');
        }
        $blockSize = unpack('N', substr($header, 10, 4))[1] ?? 0;
        self::assertBlockSize((int)$blockSize);
        $plainSize = self::u64Read(substr($header, 14, 8));
        if ($plainSize < 1) throw new RuntimeException('Taille de fichier chiffré invalide.');
        return [$header, (int)$blockSize, $plainSize];
    }

    public static function plainSize(string $path): int
    {
        [, , $size] = self::readHeader($path);
        return $size;
    }

    public static function verifyEncryptedFile(string $path, string $wrappedDek, string $context, string $expectedHash): bool
    {
        [, , $size] = self::readHeader($path);
        $hash = hash_init('sha256');
        $sink = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($sink === false) throw new RuntimeException('Vérification impossible.');
        try {
            // Chaque bloc est relu directement ; php://temp ne retient qu'un bloc à la fois.
            [, $blockSize] = self::readHeader($path);
            for ($start = 0; $start < $size; $start += $blockSize) {
                ftruncate($sink, 0); rewind($sink);
                $end = min($size - 1, $start + $blockSize - 1);
                self::streamRange($path, $wrappedDek, $context, $start, $end, $sink);
                rewind($sink);
                $plain = stream_get_contents($sink);
                if (!is_string($plain)) return false;
                hash_update($hash, $plain);
            }
            return hash_equals(strtolower($expectedHash), hash_final($hash));
        } finally {
            fclose($sink);
        }
    }

    private static function masterKey(): string
    {
        if (self::$masterKey !== null) return self::$masterKey;
        self::assertCryptoSupport();
        $path = ENCRYPTION_KEY_FILE;
        if (!is_string($path) || $path === '' || !is_file($path) || is_link($path) || !is_readable($path)) {
            throw new RuntimeException('Clé maître absente ou inaccessible.');
        }
        $resolvedPath = realpath($path);
        if ($resolvedPath === false || is_link($resolvedPath)) {
            throw new RuntimeException('Chemin de clé maître invalide.');
        }
        $webRoot = realpath(ABSPATH);
        $webRootPrefix = $webRoot === false ? '' : rtrim($webRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($webRootPrefix !== '' && str_starts_with($resolvedPath, $webRootPrefix)) {
            throw new RuntimeException('La clé maître doit être stockée hors du webroot.');
        }
        // Sur les serveurs Unix, la clé doit rester lisible uniquement par le
        // compte qui exécute PHP. Windows ne propose pas ces bits POSIX.
        $permissions = @fileperms($resolvedPath);
        if (DIRECTORY_SEPARATOR === '/' && $permissions !== false && ($permissions & 0o077) !== 0) {
            throw new RuntimeException('Les permissions de la clé maître sont trop ouvertes.');
        }
        $value = @file_get_contents($resolvedPath);
        if (!is_string($value)) throw new RuntimeException('Lecture de la clé maître impossible.');
        $value = trim($value);
        $key = base64_decode($value, true);
        if ($key === false) $key = $value;
        if (strlen($key) !== 32) throw new RuntimeException('La clé maître doit contenir exactement 32 octets.');
        return self::$masterKey = $key;
    }

    private static function assertCryptoSupport(): void
    {
        if (!function_exists('openssl_encrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            throw new RuntimeException('OpenSSL AES-256-GCM est requis pour le chiffrement.');
        }
    }

    private static function buildHeader(int $blockSize, int $plainSize, string $prefix): string
    {
        return self::MAGIC . pack('CCN', self::VERSION, 1, $blockSize) . self::u64($plainSize) . $prefix . str_repeat("\0", 6);
    }

    private static function nonce(string $header, int $index): string
    {
        return substr($header, 22, 4) . self::u64($index);
    }

    private static function aad(string $purpose, string $context): string
    {
        return 'clouddrop:v1:' . $purpose . ':' . $context;
    }

    private static function u64(int $value): string
    {
        return pack('N2', intdiv($value, 0x100000000), $value % 0x100000000);
    }

    private static function u64Read(string $value): int
    {
        $parts = unpack('Nhigh/Nlow', $value);
        if (!is_array($parts) || ($parts['high'] ?? 0) > 0x7fffffff) throw new RuntimeException('Taille de fichier non supportée.');
        return ((int)$parts['high'] * 0x100000000) + (int)$parts['low'];
    }

    private static function assertBlockSize(int $blockSize): void
    {
        if ($blockSize < 4096 || $blockSize > 1048576 || ($blockSize & ($blockSize - 1)) !== 0) {
            throw new RuntimeException('Taille de bloc de chiffrement invalide.');
        }
    }

    private static function readExact($stream, int $length): string
    {
        $value = '';
        while (strlen($value) < $length && !feof($stream)) {
            $part = fread($stream, $length - strlen($value));
            if ($part === false) break;
            $value .= $part;
        }
        if (strlen($value) !== $length) throw new RuntimeException('Fichier chiffré tronqué.');
        return $value;
    }

    private static function writeAll($stream, string $value): void
    {
        $offset = 0;
        $length = strlen($value);
        while ($offset < $length) {
            $written = fwrite($stream, substr($value, $offset));
            if ($written === false || $written === 0) throw new RuntimeException('Écriture du fichier chiffré impossible.');
            $offset += $written;
        }
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) return null;
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        return $decoded === false ? null : $decoded;
    }
}

/** Écrit un fichier chiffré à partir de fragments sans fichier clair intermédiaire. */
final class EncryptedFileWriter
{
    private $output;
    private string $buffer = '';
    private int $written = 0;
    private int $index = 0;
    private $hash;

    public function __construct(
        string $destinationPath,
        private readonly string $dek,
        private readonly string $header,
        private readonly int $blockSize,
        private readonly int $expectedSize,
    ) {
        $this->output = @fopen($destinationPath, 'xb');
        if ($this->output === false) throw new RuntimeException('Impossible de créer le fichier chiffré final.');
        $this->writeAll($header);
        $this->hash = hash_init('sha256');
    }

    public function write(string $plain): void
    {
        $this->written += strlen($plain);
        if ($this->written > $this->expectedSize) throw new RuntimeException('Assemblage du fichier trop long.');
        $this->buffer .= $plain;
        while (strlen($this->buffer) >= $this->blockSize) {
            $block = substr($this->buffer, 0, $this->blockSize);
            $this->buffer = substr($this->buffer, $this->blockSize);
            $this->writeBlock($block);
        }
    }

    /** @return array{plain_size:int,sha256:string,block_size:int} */
    public function finish(): array
    {
        try {
            if ($this->written !== $this->expectedSize) throw new RuntimeException('Assemblage du fichier incomplet.');
            if ($this->buffer !== '') {
                $this->writeBlock($this->buffer);
                $this->buffer = '';
            }
            if (!fflush($this->output)) throw new RuntimeException('Synchronisation du fichier chiffré impossible.');
            if (function_exists('fsync') && !@fsync($this->output)) throw new RuntimeException('Synchronisation durable du fichier chiffré impossible.');
            return ['plain_size' => $this->written, 'sha256' => hash_final($this->hash), 'block_size' => $this->blockSize];
        } finally {
            if (is_resource($this->output)) fclose($this->output);
        }
    }

    public function abort(): void
    {
        if (is_resource($this->output)) fclose($this->output);
    }

    private function writeBlock(string $plain): void
    {
        hash_update($this->hash, $plain);
        $this->writeAll(CryptoManager::encryptBlock($plain, $this->dek, $this->header, $this->index));
        $this->index++;
    }

    private function writeAll(string $value): void
    {
        $offset = 0;
        while ($offset < strlen($value)) {
            $bytes = fwrite($this->output, substr($value, $offset));
            if ($bytes === false || $bytes === 0) throw new RuntimeException('Écriture du fichier chiffré impossible.');
            $offset += $bytes;
        }
    }
}
