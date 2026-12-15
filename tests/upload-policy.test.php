<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/UploadPolicy.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

foreach (['run.exe', 'script.php', 'command.sh', 'page.html', 'vector.svg', 'archive.zip', 'macro.xlsb', 'program.unknownext', '.secret', 'sans-extension'] as $name) {
    $assert(is_array(UploadPolicy::validateName($name)), "Tout nom sans danger structurel doit être accepté : {$name}");
}
$assert(UploadPolicy::validateName('a.php%00.jpg')['name'] === 'a.php%00.jpg', 'Un %00 littéral ne doit pas être décodé en NUL.');
$assert(UploadPolicy::validateName('..\\..\\x') === null, 'Les séparateurs de chemin Windows doivent être refusés.');
$assert(UploadPolicy::validateName('../x') === null, 'Les séparateurs de chemin POSIX doivent être refusés.');
$assert(UploadPolicy::validateName("a\0b") === null, 'Le NUL doit être refusé.');
$assert(UploadPolicy::validateName("a\nb") === null, 'Les contrôles doivent être refusés.');
$assert(UploadPolicy::validateName("photo\u{202E}gpj.exe") === null, 'Les contrôles bidi doivent être refusés.');
$assert(UploadPolicy::validateName('') === null && UploadPolicy::validateName('.') === null && UploadPolicy::validateName('..') === null, 'Les noms vides et relatifs doivent être refusés.');
$assert(UploadPolicy::validateName(str_repeat('a', 256)) === null, 'La limite est de 255 octets après normalisation.');

if (!class_exists('Normalizer')) {
    throw new RuntimeException('L’extension PHP intl est requise pour garantir les noms Unicode NFC.');
}
$decomposed = "e\u{0301}.txt";
$normalized = UploadPolicy::validateName($decomposed);
$assert(is_array($normalized) && $normalized['name'] === "é.txt", 'Les noms doivent être normalisés en NFC.');

$assert(UploadPolicy::riskLevel('run.exe', 'application/octet-stream') === 'elevated', 'Un suffixe exécutable doit être signalé.');
$assert(UploadPolicy::riskLevel('document.docm', 'application/octet-stream') === 'elevated', 'Les macros Office doivent être signalées.');
$assert(UploadPolicy::riskLevel('macro.xlsb', 'application/octet-stream') === 'elevated', 'Les classeurs binaires Office peuvent contenir des macros.');
$assert(UploadPolicy::riskLevel('archive.tar.gz', 'application/octet-stream') === 'elevated', 'Les archives doivent être signalées.');
$assert(UploadPolicy::riskLevel('notes.txt', 'application/x-executable') === 'elevated', 'Un MIME exécutable doit être signalé indépendamment du nom.');
$assert(UploadPolicy::riskLevel('notes.txt', 'application/vnd.ms-excel') === 'elevated', 'Un MIME Office pouvant contenir du contenu actif doit être signalé.');
$assert(UploadPolicy::riskLevel('notes.txt', 'application/octet-stream') === 'normal', 'Une détection indéterminée ne bloque pas un upload.');

$assert(UploadPolicy::previewMime('jpg', 'image/jpeg') === 'image/jpeg', 'Un MIME raster cohérent doit pouvoir être prévisualisé.');
$assert(UploadPolicy::previewMime('txt', 'text/plain') === 'text/plain; charset=utf-8', 'Le texte brut doit être prévisualisé comme texte.');
foreach ([['html', 'text/html'], ['svg', 'image/svg+xml'], ['xml', 'text/xml'], ['js', 'text/javascript'], ['txt', 'text/html'], ['jpg', 'text/plain']] as [$extension, $mime]) {
    $assert(UploadPolicy::previewMime($extension, $mime) === null, "L’aperçu doit être refusé pour {$extension} / {$mime}.");
}

fwrite(STDOUT, "Tests UploadPolicy réussis.\n");
