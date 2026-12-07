<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/UploadPolicy.php';

if (!class_exists('finfo')) {
    fwrite(STDERR, "Fileinfo est requis pour les tests MIME.\n");
    exit(2);
}

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'clouddrop-policy-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700)) throw new RuntimeException('Impossible de créer le répertoire temporaire.');

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$write = static function (string $name, string $content) use ($directory): string {
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    if (file_put_contents($path, $content) !== strlen($content)) throw new RuntimeException('Écriture de fixture impossible.');
    return $path;
};
$makeZip = static function (string $entryName, string $content): string {
    $nameLength = strlen($entryName);
    $dataLength = strlen($content);
    $crc = crc32($content);
    $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $dataLength, $dataLength, $nameLength, 0)
        . $entryName . $content;
    $central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, $dataLength, $dataLength,
        $nameLength, 0, 0, 0, 0, 0, 0) . $entryName;
    $end = pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($central), strlen($local), 0);
    return $local . $central . $end;
};

try {
    // JPEG 1x1 minimal and a recognizable PNG header.
    $jpeg = hex2bin('ffd8ffe000104a46494600010100000100010000ffd9');
    $png = hex2bin('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c489');
    $jpegPath = $write('photo.jpg', (string)$jpeg);
    $pngPath = $write('photo.png', (string)$png);
    $scriptAsImage = $write('renamed.jpg', "#!/bin/sh\necho unsafe\n");
    $phpAsImage = $write('php-source.jpg', "<?php echo 'unsafe'; ?>");
    $plainText = $write('notes.txt', "CloudDrop text fixture\n");
    $binary = $write('opaque.bin', random_bytes(128));
    $emptyPath = $write('empty.jpg', '');
    $zipPath = $write('archive.zip', $makeZip('readme.txt', 'CloudDrop archive fixture'));
    $docxPath = $write('document.docx', $makeZip('word/document.xml', '<document/>'));
    $docxMime = UploadPolicy::validatedMime($docxPath, 'docx');

    $assert(UploadPolicy::validatedMime($jpegPath, 'jpg') === 'image/jpeg', 'Un JPEG valide doit être accepté.');
    $assert(UploadPolicy::validatedMime($pngPath, 'png') === 'image/png', 'Un PNG valide doit être accepté.');
    $assert(UploadPolicy::validatedMime($jpegPath, 'png') === null, 'Un JPEG renommé en PNG doit être refusé.');
    $assert(UploadPolicy::validatedMime($scriptAsImage, 'jpg') === null, 'Un script renommé en image doit être refusé.');
    $assert(UploadPolicy::validatedMime($phpAsImage, 'jpg') === null, 'Un fichier PHP renommé en image doit être refusé.');
    $assert(UploadPolicy::earlyMimeStatusContent("<?php echo 'unsafe'; ?>", 'txt') === 'rejected', 'Un contenu PHP ne doit pas passer sous une extension texte.');
    $assert(UploadPolicy::validatedMime($plainText, 'txt') !== null, 'Un fichier texte valide doit être accepté.');
    $assert(UploadPolicy::validatedMime($zipPath, 'zip') === 'application/zip', 'Une archive ZIP valide doit être acceptée.');
    $assert(UploadPolicy::validatedMime($zipPath, 'docx') === 'application/zip', 'Un DOCX détecté seulement comme ZIP doit être accepté.');
    $assert(in_array($docxMime, ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'], true), 'Un DOCX valide doit être accepté.');
    $assert(UploadPolicy::validatedMime($emptyPath, 'jpg') === null, 'Un fichier vide doit être refusé.');
    $assert(UploadPolicy::earlyMimeStatus($binary, 'zip') === 'unknown', 'application/octet-stream doit attendre la validation finale.');

    foreach (['script.php', 'double.php.jpg', 'installer.exe', 'run.sh', 'tool.py', 'app.js', 'book.xlsm', '.htaccess', 'sans-extension'] as $name) {
        $assert(UploadPolicy::validateName($name) === null, "Le nom dangereux ou sans extension doit être refusé : {$name}");
    }
    $assert(UploadPolicy::validateName('archive.zip') !== null, 'Une archive avec extension autorisée doit passer le contrôle de nom.');
    fwrite(STDOUT, "Tests UploadPolicy réussis.\n");
} finally {
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) @unlink($path);
    @rmdir($directory);
}
