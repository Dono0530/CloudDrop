<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    // STDERR n'est pas défini par les SAPIs web : ne pas produire un 500 si
    // une configuration Apache expose accidentellement ce répertoire.
    http_response_code(404);
    exit;
}

$path = $argv[1] ?? '';
if (!is_string($path) || $path === '' || !str_starts_with($path, '/')) {
    fwrite(STDERR, "Usage : php bin/generate_master_key.php /etc/clouddrop/master.key\n");
    exit(1);
}
if (file_exists($path) || is_link($path)) {
    fwrite(STDERR, "Refus : le fichier de clé existe déjà. Ne l'écrasez jamais sans rotation planifiée.\n");
    exit(1);
}
$directory = dirname($path);
if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
    fwrite(STDERR, "Impossible de créer le dossier de clé.\n");
    exit(1);
}
$handle = @fopen($path, 'x');
if ($handle === false) {
    fwrite(STDERR, "Impossible de créer la clé.\n");
    exit(1);
}
$key = base64_encode(random_bytes(32)) . PHP_EOL;
if (fwrite($handle, $key) !== strlen($key)) {
    fclose($handle); @unlink($path);
    fwrite(STDERR, "Écriture de la clé impossible.\n");
    exit(1);
}
fclose($handle);
chmod($path, 0600);
fwrite(STDOUT, "Clé créée. Sauvegardez-la hors ligne avant d'activer le chiffrement : {$path}\n");
