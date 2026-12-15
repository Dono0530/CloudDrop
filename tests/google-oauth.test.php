<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/GoogleOAuth.php';
require_once __DIR__ . '/../includes/Avatar.php';

function google_test_assert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function google_test_base64url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

$sessionBeforePendingTest = $_SESSION ?? null;
$queryBeforePendingTest = $_GET ?? [];
$nowForPendingTest = time();
$_SESSION = ['google_oauth_pending' => [
    'delete-state' => ['state' => 'delete-state', 'nonce' => 'n1', 'verifier' => 'v1', 'mode' => 'delete', 'user_id' => 42, 'created_at' => $nowForPendingTest],
    'link-state' => ['state' => 'link-state', 'nonce' => 'n2', 'verifier' => 'v2', 'mode' => 'link', 'user_id' => 43, 'created_at' => $nowForPendingTest],
]];
$_GET = ['state' => 'delete-state', 'code' => 'delete-test-code'];
google_test_assert(GoogleOAuth::pendingCallbackMode() === 'delete', 'Le mode du callback doit provenir de l’état OAuth associé à la session.');
$pendingContext = GoogleOAuth::consumeCallback();
google_test_assert($pendingContext['mode'] === 'delete' && $pendingContext['user_id'] === 42, 'Le callback doit consommer le flux demandé, même si un autre onglet a un flux OAuth en attente.');
google_test_assert(isset($_SESSION['google_oauth_pending']['link-state']), 'Consommer un flux ne doit pas invalider un autre onglet.');

$_SESSION = ['google_oauth_pending' => [
    'state' => 'legacy-state', 'nonce' => 'legacy-nonce', 'verifier' => 'legacy-verifier',
    'mode' => 'link', 'user_id' => 44, 'created_at' => $nowForPendingTest,
]];
$_GET = ['state' => 'legacy-state', 'code' => 'legacy-test-code'];
$legacyContext = GoogleOAuth::consumeCallback();
google_test_assert($legacyContext['mode'] === 'link' && $legacyContext['user_id'] === 44, 'Les sessions OAuth de l’ancien format doivent rester valides pendant le déploiement.');

$pendingPasswordHash = password_hash('temporary-test-password', PASSWORD_DEFAULT);
$_SESSION = ['google_oauth_pending' => [
    'password-state' => [
        'state' => 'password-state', 'nonce' => 'password-nonce', 'verifier' => 'password-verifier',
        'mode' => 'password', 'user_id' => 45, 'password_hash' => $pendingPasswordHash, 'created_at' => $nowForPendingTest,
    ],
]];
$_GET = ['state' => 'password-state', 'code' => 'password-test-code'];
$passwordContext = GoogleOAuth::consumeCallback();
google_test_assert(
    $passwordContext['mode'] === 'password' && $passwordContext['user_id'] === 45
        && hash_equals($pendingPasswordHash, (string)$passwordContext['password_hash']),
    'La confirmation Google doit préserver le hash du mot de passe dans le flux OAuth associé.'
);
google_test_assert(!isset($_SESSION['google_oauth_pending']), 'Le hash temporaire doit être effacé après la consommation du callback.');

$_SESSION = ['google_oauth_pending' => [
    'expired-state' => ['state' => 'expired-state', 'mode' => 'password', 'created_at' => $nowForPendingTest - 601],
]];
$_GET = ['state' => 'expired-state'];
google_test_assert(GoogleOAuth::pendingCallbackMode() === null, 'Un callback expiré ne doit pas garder son mode ou son hash en session.');
google_test_assert(!isset($_SESSION['google_oauth_pending']), 'Les données OAuth expirées doivent être supprimées de la session.');

$redirectPage = GoogleOAuth::authorizationRedirectPage(
    'https://accounts.google.com/o/oauth2/v2/auth?state=redirect-state&client_id=test-client'
);
google_test_assert(
    str_contains($redirectPage, 'http-equiv="refresh"')
        && str_contains($redirectPage, 'state=redirect-state&amp;client_id=test-client')
        && str_contains($redirectPage, 'Cliquez ici si la redirection ne démarre pas.'),
    'Un démarrage OAuth POST doit passer par une page locale qui redirige ensuite vers Google.'
);
$invalidRedirectRejected = false;
try {
    GoogleOAuth::authorizationRedirectPage('https://attacker.example/o/oauth2/v2/auth?state=test');
} catch (InvalidArgumentException) {
    $invalidRedirectRejected = true;
}
google_test_assert($invalidRedirectRejected, 'La page intermédiaire doit refuser toute redirection qui ne vise pas Google.');

if (is_array($sessionBeforePendingTest)) $_SESSION = $sessionBeforePendingTest;
else unset($_SESSION);
$_GET = $queryBeforePendingTest;

$pseudoBuilder = new ReflectionMethod(GoogleOAuth::class, 'pseudoBase');
google_test_assert(
    $pseudoBuilder->invoke(null, ['name' => 'Jean Dupont', 'given_name' => 'Jean', 'email' => 'jean@example.com']) === 'Jean_Dupont',
    'Le pseudo doit venir du nom Google complet et rester lisible.'
);
google_test_assert(
    $pseudoBuilder->invoke(null, ['name' => 'Élodie Noël', 'given_name' => 'Élodie', 'email' => 'elodie@example.com']) === 'Elodie_Noel',
    'Le pseudo doit translittérer les caractères accentués vers le format CloudDrop.'
);
$photoUrlCheck = new ReflectionMethod(Avatar::class, 'isGooglePhotoUrl');
google_test_assert($photoUrlCheck->invoke(null, 'https://lh4.googleusercontent.com/a/profile.jpg') === true, 'Une photo Google valide doit être autorisée.');
google_test_assert($photoUrlCheck->invoke(null, 'https://googleusercontent.com.attacker.example/profile.jpg') === false, 'Une photo hors domaine Google doit être refusée.');
google_test_assert($photoUrlCheck->invoke(null, 'http://lh4.googleusercontent.com/profile.jpg') === false, 'Une URL HTTP doit être refusée.');

$privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
if (!$privateKey instanceof OpenSSLAsymmetricKey) throw new RuntimeException('Impossible de créer une clé de test.');
$keyDetails = openssl_pkey_get_details($privateKey);
$rsa = $keyDetails['rsa'] ?? null;
if (!is_array($rsa) || !is_string($rsa['n'] ?? null) || !is_string($rsa['e'] ?? null)) {
    throw new RuntimeException('Impossible de lire la clé de test.');
}
$jwks = ['keys' => [[
    'kty' => 'RSA',
    'use' => 'sig',
    'alg' => 'RS256',
    'kid' => 'test-key',
    'n' => google_test_base64url($rsa['n']),
    'e' => google_test_base64url($rsa['e']),
]]];
$now = time();
$baseClaims = [
    'iss' => 'https://accounts.google.com',
    'aud' => 'cloud-drop-test-client',
    'sub' => 'google-test-subject-123',
    'email' => 'test@example.com',
    'email_verified' => true,
    'iat' => $now,
    'exp' => $now + 3600,
    'nonce' => 'expected-test-nonce',
];
$makeToken = static function (array $claims, string $kid = 'test-key') use ($privateKey): string {
    $header = google_test_base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $kid], JSON_THROW_ON_ERROR));
    $payload = google_test_base64url(json_encode($claims, JSON_THROW_ON_ERROR));
    $message = $header . '.' . $payload;
    if (!openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('Impossible de signer le jeton de test.');
    }
    return $message . '.' . google_test_base64url($signature);
};

$verified = GoogleOAuth::verifyIdTokenWithJwks(
    $makeToken($baseClaims), $jwks, 'expected-test-nonce', 'cloud-drop-test-client', $now
);
google_test_assert($verified['sub'] === $baseClaims['sub'], 'Le jeton OIDC valide doit être accepté.');

$invalidCases = [
    'nonce incorrect' => [array_replace($baseClaims, ['nonce' => 'other-nonce']), 'expected-test-nonce', 'cloud-drop-test-client'],
    'audience incorrecte' => [$baseClaims, 'expected-test-nonce', 'another-client'],
    'jeton expiré' => [array_replace($baseClaims, ['exp' => $now - 1]), 'expected-test-nonce', 'cloud-drop-test-client'],
    'issuer incorrect' => [array_replace($baseClaims, ['iss' => 'https://attacker.example']), 'expected-test-nonce', 'cloud-drop-test-client'],
    'courriel non vérifié' => [array_replace($baseClaims, ['email_verified' => false]), 'expected-test-nonce', 'cloud-drop-test-client'],
];
foreach ($invalidCases as $label => [$claims, $nonce, $audience]) {
    try {
        GoogleOAuth::verifyIdTokenWithJwks($makeToken($claims), $jwks, $nonce, $audience, $now);
    } catch (Throwable) {
        continue;
    }
    throw new RuntimeException('Le vérificateur doit refuser le cas : ' . $label);
}

$validToken = $makeToken($baseClaims);
$parts = explode('.', $validToken);
$parts[2][0] = $parts[2][0] === 'A' ? 'B' : 'A';
try {
    GoogleOAuth::verifyIdTokenWithJwks(implode('.', $parts), $jwks, 'expected-test-nonce', 'cloud-drop-test-client', $now);
} catch (Throwable) {
    echo "Google OIDC, profile name, and photo safety tests passed.\n";
    exit(0);
}
throw new RuntimeException('Le vérificateur doit refuser une signature modifiée.');
