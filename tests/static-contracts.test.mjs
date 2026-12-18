import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const source = relative => fs.readFileSync(path.join(root, relative), 'utf8');

test('les URL courtes ciblent uniquement les pages prévues et les anciens POST restent intacts', () => {
  const rules = source('.htaccess').replaceAll('\r\n', '\n');
  for (const [url, script] of Object.entries({
    connexion: 'auth/login.php', inscription: 'auth/register.php', email: 'auth/mail.php',
    profil: 'php/profile.php', fichiers: 'php/download.php', upload: 'php/upload.php',
    partage: 'php/share.php', admin: 'admin/index.php'
  })) {
    assert.ok(rules.includes('RewriteRule ^' + url + '/?$ ' + script + ' [END]'));
    assert.ok(rules.includes('RewriteCond %{REQUEST_METHOD} ^(?:GET|HEAD)$\nRewriteRule ^' +
      script.replace('.', '[.]') + '$ /' + url + (url === 'admin' ? '/' : '') + ' [R=302,L,NE]'));
  }
  assert.doesNotMatch(source('includes/SiteHeader.php'), /(?:href|action)="[^"]*\.php/);
});

test('tous les comptes utilisent Go et le curseur de reprise', () => {
  for (const name of ['chunk', 'cancel', 'progress', 'resume']) {
    const controller = source('php/upload_' + name + '.php');
    assert.doesNotMatch(controller, /UPLOAD_V2_USERS|v2Pilot/);
    assert.match(controller, /session_write_close/);
  }
  assert.match(source('includes/CryptoManager.php'), /proc_open\(\['\/usr\/local\/libexec\/clouddrop-upload'\]/);
  assert.match(source('php/upload_chunk.php'), /UploadStorage::advanceCursor/);
  assert.doesNotMatch(source('js/upload.js'), /uploadConfig.adaptive/);
});

test('les fichiers ne peuvent plus être rendus publics par l’application', () => {
  const fileManager = source('includes/FileManager.php');
  const upload = source('js/upload.js');
  const uploadPage = source('php/upload.php');
  const schema = source('config/schema.sql');
  assert.doesNotMatch(fileManager, /is_public|setFileVisibility/);
  assert.doesNotMatch(upload, /X-File-Public|isPublic/);
  assert.doesNotMatch(uploadPage, /visibilitySelect|Public — visible/);
  assert.doesNotMatch(schema, /is_public|idx_is_public/);
  assert.match(fileManager, /if \(\$userId === null\) return false;/);
});

test('la politique accepte tout contenu, valide les noms et limite les aperçus aux formats inertes', () => {
  const policy = source('includes/UploadPolicy.php');
  const upload = source('php/upload_chunk.php');
  const preview = source('php/preview_serve.php');
  const sharedPreview = source('php/share_preview.php');
  assert.doesNotMatch(policy, /DEFAULT_ALLOWED_EXTENSIONS|FORBIDDEN_EXTENSIONS|mimeMatchesExtension|extensionAllowed/);
  assert.match(policy, /Normalizer::normalize\(\$name, \\Normalizer::FORM_C\)/);
  assert.match(policy, /ELEVATED_EXTENSIONS/);
  assert.match(policy, /ELEVATED_MIMES/);
  assert.doesNotMatch(upload, /earlyMimeStatus|validatedMime/);
  assert.doesNotMatch(source('js/upload.js'), /ALLOWED_EXTENSIONS|allowed_extensions/);
  assert.doesNotMatch(source('php/upload.php'), /allowed_extensions/);
  assert.match(upload, /UploadPolicy::validateName/);
  assert.match(preview, /UploadPolicy::previewMime/);
  assert.match(sharedPreview, /UploadPolicy::previewMime/);
  assert.match(policy, /'txt' => \['mime' => 'text\/plain; charset=utf-8'/);
  assert.doesNotMatch(policy.slice(policy.indexOf('private const PREVIEW_TYPES'), policy.indexOf('private const ELEVATED_EXTENSIONS')), /'html'|'svg'|'xml'|'js'|'xhtml'/);
  assert.match(source('includes/FileManager.php'), /UploadPolicy::previewMime\(\$ext, \$mimeType\)/);
  assert.match(source('uploads/.htaccess'), /Require all denied/);
  assert.match(source('.htaccess'), /RewriteRule \^\(\?:config\|includes\|bin\|tests\|uploads\)/);
});

test('la finalisation ne lance aucun scanner ou programme externe sur le contenu reçu', () => {
  const uploadPath = [
    source('php/upload_chunk.php'),
    source('php/maintenance/finalize_uploads.php'),
    source('includes/UploadAssembler.php'),
    source('includes/CryptoManager.php'),
    source('includes/UploadFinalizer.php'),
  ].join('\n');
  assert.doesNotMatch(uploadPath, /clamav|yara|antivirus|malware.?scanner/i);
});

test('la migration idempotente privatise les anciennes entrées avant de retirer la colonne', () => {
  const migration = source('config/migrations/20261201_private_file_sharing.sql');
  assert.match(migration, /UPDATE files SET is_public = 0/);
  assert.match(migration, /DROP INDEX idx_is_public/);
  assert.match(migration, /DROP COLUMN is_public/);
  assert.match(migration, /information_schema/);
  assert.match(source('config/migrate_all.sql'), /DROP COLUMN is_public/);
});

test('les deux nouveaux endpoints sont POST-only et protégés par CSRF', () => {
  for (const file of ['php/create_folder.php', 'php/folder_share_lookup.php']) {
    const php = source(file);
    assert.match(php, /REQUEST_METHOD[^\n]*POST/);
    assert.match(php, /Auth::validateCsrf/);
    assert.match(php, /Auth::isLoggedIn/);
  }
  assert.match(source('php/create_folder.php'), /->createFolder\(/);
  assert.match(source('php/folder_share_lookup.php'), /searchFolderShareCandidates/);
  assert.match(source('php/folder_share_lookup.php'), /\['count'\] >= 60/);
});

test('l’autocomplétion ne renvoie que les champs nécessaires au partage', () => {
  const fileManager = source('includes/FileManager.php');
  const lookup = fileManager.slice(fileManager.indexOf('public function searchFolderShareCandidates'), fileManager.indexOf('public function getFolderSharesForFolder'));
  assert.match(lookup, /SELECT u\.id, u\.pseudo/);
  assert.doesNotMatch(lookup, /email|password|ip_address/i);
  assert.match(lookup, /LIMIT 10/);
  assert.match(source('php/download.php'), /aria-autocomplete="list"/);
});

test('un lien de partage valide reste la seule voie anonyme vers les fichiers', () => {
  const fileManager = source('includes/FileManager.php');
  const download = source('php/download_file.php');
  const tokenPage = source('php/share.php');
  assert.match(fileManager, /public function canAccessFile/);
  assert.match(download, /Auth::isLoggedIn\(\) \? \(int\)\$_SESSION\['user_id'\] : null/);
  assert.match(download, /\$fm->canAccessFile/);
  assert.match(tokenPage, /getShareByToken/);
  assert.match(tokenPage, /token/);
});

test('le dashboard inclut les fichiers accessibles dans les dossiers partagés', () => {
  const dashboard = source('php/dashboard.php');
  assert.match(dashboard, /visible_to_user_id/);
  assert.doesNotMatch(dashboard.slice(0, dashboard.indexOf('?>')), /getFiles\(\['user_id'/);
  const manager = source('includes/FileManager.php');
  assert.match(manager, /f\.folder_id IN \(SELECT id FROM accessible_folders\)/);
  assert.match(manager, /SELECT id FROM folders WHERE user_id = \?/);
  assert.match(manager, /SUM\(a\.user_id = \?\) > 0 THEN 'owner'/);
});

test('l’accueil applique les mêmes droits de visibilité aux administrateurs', () => {
  const home = source('index.php');
  assert.match(home, /if \(\$loggedIn\) \{\s*\$recentFilters\['visible_to_user_id'\]/);
  assert.doesNotMatch(home, /\$loggedIn && !\$isAdmin/);
  assert.match(home, /Ui::escape\(\$file\['original_name'\]\)/);
});

test('les filtres de fichiers utilisent une interface dédiée et responsive', () => {
  const files = source('php/download.php');
  const css = source('css/modern.css');
  assert.match(files, /explorer-filter-form/);
  assert.match(files, /explorer-search/);
  assert.match(files, /fileSort/);
  assert.match(files, /fileExtension/);
  assert.match(files, /file-filter-select/);
  assert.match(files, /js\/file-filters\.js/);
  assert.match(files, /explorer-reset/);
  assert.match(css, /\.explorer-toolbar/);
  assert.match(css, /\.explorer-sort/);
  assert.match(css, /\.explorer-type-filter/);
  assert.match(css, /\.file-filter-select/);
  const filterScript = source('js/file-filters.js');
  assert.match(filterScript, /aria-haspopup/);
  assert.match(filterScript, /role', 'listbox'/);
  assert.match(filterScript, /file-filter-select-option/);
  assert.match(css, /\.explorer-reset/);
  assert.match(css, /@media \(max-width: 575\.98px\)/);
});

test('les menus mobiles utilisent les mêmes points de rupture et des contrôles accessibles', () => {
  const css = source('css/modern.css');
  const header = source('includes/SiteHeader.php');
  const admin = source('includes/AdminNavigation.php');
  const script = source('js/theme.js');
  assert.match(css, /max-width:\s*991\.98px/);
  assert.match(header, /aria-expanded="false"/);
  assert.match(admin, /aria-controls="adminSectionLinks"/);
  assert.match(script, /event\.key === 'Escape'/);
});

test('les bibliothèques Bootstrap sont locales et les pages ne dépendent plus du CDN', () => {
  const files = ['index.php', 'legal.php', 'auth/login.php', 'auth/register.php', 'admin/index.php',
    'php/dashboard.php', 'php/download.php', 'php/upload.php', 'php/preview.php', 'php/profile.php',
    'php/share.php', 'php/shares.php', 'includes/ErrorPage.php', 'includes/SiteControl.php'];
  assert.ok(fs.statSync(path.join(root, 'assets/vendor/bootstrap/bootstrap.min.css')).size > 100000);
  assert.ok(fs.statSync(path.join(root, 'assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2')).size > 100000);
  for (const file of files) {
    const text = source(file);
    assert.doesNotMatch(text, /cdn\.jsdelivr\.net/, file);
    assert.match(text, /assets\/vendor\/bootstrap/, file);
  }
});

test('le chiffrement par blocs et le refus d’accès admin sont câblés côté serveur', () => {
  const crypto = source('includes/CryptoManager.php');
  const stream = source('includes/FileStream.php');
  const manager = source('includes/FileManager.php');
  assert.match(crypto, /aes-256-gcm/);
  assert.match(crypto, /streamRange/);
  assert.match(crypto, /encryptTemporaryChunk/);
  assert.match(stream, /CryptoManager::streamRange/);
  const access = manager.slice(manager.indexOf('public function canAccessFile'), manager.indexOf('public function canWriteFile'));
  assert.doesNotMatch(access, /if \(\$isAdmin\) return true/);
  const adminFiles = source('admin/views/files.php');
  assert.match(adminFiles, /sans accéder aux contenus privés/i);
  assert.doesNotMatch(adminFiles, /original_name|FileStream::|FileDownloadHeaders::/);
});

test('la clé maître de chiffrement est refusée dans le webroot ou avec des droits Unix trop ouverts', () => {
  const crypto = source('includes/CryptoManager.php');
  assert.match(crypto, /realpath\(ABSPATH\)/);
  assert.match(crypto, /La clé maître doit être stockée hors du webroot/);
  assert.match(crypto, /fileperms/);
  assert.match(crypto, /0o077/);
});

test('les actions super-admin demandent le mot de passe dans une fenêtre dédiée', () => {
  const admin = source('admin/index.php');
  const admins = source('admin/views/admins.php');
  const users = source('admin/views/users.php');
  const modal = source('includes/SuperAdminPasswordModal.php');
  assert.match(admin, /SuperAdminPasswordModal\.php/);
  assert.match(admins, /data-superadmin-password/);
  assert.match(users, /data-superadmin-password/);
  assert.doesNotMatch(admins, /type="password"[^>]*name="current_password"/);
  assert.doesNotMatch(users, /type="password"[^>]*name="current_password"/);
  assert.match(modal, /pendingForm\.requestSubmit\(\)/);
  assert.match(modal, /name = 'current_password'/);
});

test('la gestion des liens de partage reste compacte et responsive', () => {
  const shares = source('php/shares.php');
  const css = source('css/modern.css');
  const linksSection = shares.slice(0, shares.indexOf('Dossiers partagés'));
  assert.match(linksSection, /share-management-list/);
  assert.match(linksSection, /Réglages et historique/);
  assert.match(linksSection, /update_share_expiry/);
  assert.match(linksSection, /update_share_settings/);
  assert.match(linksSection, /delete_share/);
  assert.doesNotMatch(linksSection, /<table class="table-modern">/);
  assert.match(css, /\.share-management-list/);
  assert.match(css, /@media \(max-width: 575\.98px\)/);
});

test('les liens acceptent une échéance personnalisée avec des limites côté serveur', () => {
  const manager = source('includes/FileManager.php');
  const actions = source('php/actions.php');
  assert.match(source('config/init.php'), /SHARE_MAX_DURATION_HOURS/);
  assert.match(manager, /resolveShareExpiry/);
  assert.match(manager, /\+5 minutes/);
  assert.match(manager, /SHARE_MAX_DURATION_HOURS/);
  assert.match(actions, /custom_expiry_at/);
  for (const page of ['php/download.php', 'php/dashboard.php']) {
    assert.match(source(page), /includes\/ShareModal\.php/);
    assert.match(source(page), /js\/share-modal\.js/);
  }
  for (const file of ['includes/ShareModal.php', 'php/shares.php']) {
    assert.match(source(file), /custom_expiry_at|shareCustomExpiry/, file);
    assert.match(source(file), /data-share-expiry-picker/, file);
  }
  const picker = source('js/share-expiry.js');
  assert.match(picker, /presetInput\.disabled = custom/);
  assert.match(picker, /customInput\.disabled = !custom/);
  assert.match(source('css/modern.css'), /\.share-expiry-mode/);
});

test('l’aperçu d’un lien partagé utilise un lecteur adapté au fichier', () => {
  const share = source('php/share.php');
  const preview = source('php/share_preview.php');
  assert.match(share, /previewIsImage/);
  assert.match(share, /<video controls/);
  assert.match(share, /<audio controls/);
  assert.match(share, /share-link-preview-content/);
  assert.doesNotMatch(share, /sandbox="allow-same-origin"/);
  assert.match(preview, /Content-Security-Policy: sandbox/);
  assert.match(preview, /form-action 'none'/);
  assert.match(preview, /Cross-Origin-Resource-Policy: same-origin/);
});

test('les scripts internes et les contrats de test ne sont jamais servis par HTTP', () => {
  const rootRules = source('.htaccess');
  assert.match(rootRules, /config\|includes\|bin\|tests\|uploads/);
  assert.match(rootRules, /\[F,NC,L\]/);
  for (const file of ['bin/.htaccess', 'tests/.htaccess']) {
    assert.match(source(file), /Require all denied/, file);
  }
  for (const file of ['bin/generate_master_key.php', 'bin/migrate_encryption.php']) {
    const guard = source(file).slice(0, 500);
    assert.match(guard, /PHP_SAPI !== 'cli'/, file);
    assert.match(guard, /http_response_code\(404\)/, file);
  }
});

test('les confirmations de mot de passe sensibles sont freinées côté serveur', () => {
  const auth = source('includes/Auth.php');
  const config = source('config/init.php');
  const example = source('config/config.example.php');
  assert.match(config, /SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS/);
  assert.match(config, /SENSITIVE_PASSWORD_ACCOUNT_MAX_ATTEMPTS/);
  assert.match(example, /SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS/);
  assert.match(auth, /reauth:/);
  assert.match(auth, /SENSITIVE_PASSWORD_IP_MAX_ATTEMPTS/);
  assert.match(auth, /SENSITIVE_PASSWORD_ACCOUNT_MAX_ATTEMPTS/);
  assert.match(auth, /isSensitivePasswordRateLimited/);
  assert.match(source('admin/index.php'), /Trop de tentatives de confirmation/);
  assert.match(source('php/profile.php'), /Trop de tentatives\. Réessayez plus tard/);
});

test('le bannissement n’interpole plus de valeur dans la requête SQL', () => {
  const admin = source('admin/index.php');
  assert.match(admin, /banned_until = \?, ban_reason = \? WHERE id = \?/);
  assert.doesNotMatch(admin, /\$untilSql/);
});

test('la connexion attend Turnstile et les dates sont affichées en heure française', () => {
  const login = source('auth/login.php');
  const ui = source('includes/Ui.php');
  assert.match(login, /id="loginSubmit"/);
  assert.match(login, /disabled aria-describedby="loginTurnstileStatus"/);
  assert.match(login, /cloudDropTurnstileSuccess/);
  assert.match(login, /button\.disabled = !valid/);
  assert.match(source('config/Database.php'), /SET time_zone = '\+00:00'/);
  assert.match(ui, /new DateTimeZone\('UTC'\)/);
  assert.match(ui, /new DateTimeZone\('Europe\/Paris'\)/);
  assert.match(source('index.php'), /Ui::formatDate\(\$file\['uploaded_at'\]/);
  assert.match(source('php/shares.php'), /Ui::timestamp\(\$share\['expires_at'\]\)/);
  assert.match(source('php/share.php'), /replace\(' ', 'T'\) \+ 'Z'/);
});

test('Ui::asset valide les chemins avec des slashs sans erreur de délimiteur PCRE', () => {
  const ui = source('includes/Ui.php');
  assert.ok(ui.includes("preg_match('~"));
  assert.ok(ui.includes('[A-Za-z0-9_./-]+'));
});

test('les pages PHP démarrent sans BOM avant l’initialisation de session', () => {
  const files = ['index.php', 'auth/login.php', 'auth/register.php', 'php/dashboard.php',
    'php/download.php', 'php/preview.php', 'php/profile.php', 'php/upload.php'];
  for (const file of files) assert.notEqual(source(file).charCodeAt(0), 0xFEFF, file);
});

test('le profil gère une photo privée avec validation serveur et migration idempotente', () => {
  const profile = source('php/profile.php');
  const avatar = source('php/avatar.php');
  const helper = source('includes/Avatar.php');
  const migration = source('config/migrations/20261203_profile_avatar.sql');
  assert.match(profile, /enctype="multipart\/form-data"/);
  assert.match(profile, /Auth::validateCsrf/);
  assert.match(profile, /finfo\(FILEINFO_MIME_TYPE\)/);
  assert.match(profile, /getimagesize/);
  assert.match(profile, /move_uploaded_file/);
  assert.match(profile, /Avatar::MAX_BYTES/);
  assert.match(profile, /remove_avatar/);
  assert.match(profile, /session_version = session_version \+ 1/);
  assert.match(profile, /Auth::refreshSession\(\)/);
  assert.match(source('includes/Auth.php'), /session_regenerate_id\(true\)/);
  assert.match(avatar, /Auth::isLoggedIn/);
  assert.match(avatar, /Avatar::validFilename/);
  assert.match(avatar, /\$_GET\['u'\]/);
  assert.match(avatar, /FILTER_VALIDATE_INT/);
  assert.match(helper, /image\/jpeg/);
  assert.match(helper, /image\/png/);
  assert.match(helper, /image\/webp/);
  assert.doesNotMatch(helper, /image\/svg/);
  assert.match(source('config/schema.sql'), /avatar_filename/);
  assert.match(source('config/migrate_all.sql'), /avatar_filename/);
  assert.match(migration, /information_schema\.COLUMNS/);
  assert.match(source('js/profile.js'), /profileAvatarInput/);
  assert.match(source('css/modern.css'), /\.profile-avatar-shell/);
});

test('les avatars sont affichés dans les listes connectées et l’upload cible le dossier courant', () => {
  const manager = source('includes/FileManager.php');
  const header = source('includes/SiteHeader.php');
  const files = source('php/download.php');
  const styles = source('css/modern.css');
  assert.match(source('includes/Avatar.php'), /public static function render/);
  assert.match(manager, /u\.avatar_filename as uploader_avatar_filename/);
  assert.match(manager, /u\.id, u\.pseudo, u\.avatar_filename/);
  assert.match(header, /Avatar::render/);
  assert.match(files, /Importer un fichier/);
  assert.match(files, /href="\/upload<\?= \$folderId/);
  assert.match(files, /Avatar::render/);
  assert.match(source('php/dashboard.php'), /Avatar::render/);
  assert.match(styles, /\.site-nav-avatar \.avatar\s*\{[^}]*width:\s*22px/);
  assert.match(styles, /\.file-meta-user \.avatar\s*\{[^}]*width:\s*20px/);
});

test('un upload interrompu se reprend uniquement par son propriétaire pendant 10 minutes', () => {
  const resume = source('php/upload_resume.php');
  const chunk = source('php/upload_chunk.php');
  const purge = source('php/maintenance/purge_uploads.php');
  const upload = source('js/upload.js');
  assert.match(source('config/init.php'), /UPLOAD_RESUME_TTL[^\n]*600/);
  assert.match(source('config/config.example.php'), /UPLOAD_RESUME_TTL[^\n]*600/);
  assert.match(resume, /REQUEST_METHOD[^\n]*POST/);
  assert.match(resume, /Auth::isLoggedIn/);
  assert.match(resume, /Auth::validateCsrf/);
  assert.match(resume, /\^\[a-f0-9\]\{32,64\}/);
  assert.match(resume, /\$_SESSION\['user_id'\]/);
  assert.match(resume, /UPLOAD_RESUME_TTL/);
  assert.match(resume, /received_chunks/);
  assert.match(upload, /RESUME_ENDPOINT/);
  assert.match(upload, /RESUME_STORAGE_KEY/);
  assert.match(upload, /\^\[a-f0-9\]\{32,64\}/);
  assert.match(upload, /CHUNK_CONCURRENCY/);
  assert.match(chunk, /UPLOAD_CHUNK_CONCURRENCY/);
  assert.match(source('config/init.php'), /UPLOAD_CHUNK_CONCURRENCY[^\n]*3/);
  assert.match(source('config/config.example.php'), /UPLOAD_CHUNK_CONCURRENCY[^\n]*3/);
  assert.match(chunk, /Trop de morceaux sont déjà en cours/);
  assert.match(purge, /str_ends_with\(\$suffix, '\.lock'\)/);
  assert.match(upload, /beforeunload/);
  assert.match(upload, /_loadResumeState/);
  assert.match(chunk, /@touch\(\$paths\['meta'\]\)/);
  assert.match(chunk, /disk_free_space\(TEMP_DIR\)/);
  assert.match(chunk, /disk_free_space\(UPLOAD_DIR\)/);
  assert.match(chunk, /upload_chunk_response\(507/);
  assert.match(chunk, /Espace disque insuffisant/);
  assert.match(purge, /UPLOAD_RESUME_TTL/);
  assert.match(purge, /: 600/);
});

test('les uploads sont assemblés, hachés et chiffrés en flux sans rejet MIME', () => {
  const chunk = source('php/upload_chunk.php');
  const finalizer = source('php/maintenance/finalize_uploads.php');
  const crypto = source('includes/CryptoManager.php');
  assert.match(chunk, /encryptTemporaryChunkStream/);
  assert.match(finalizer, /UploadAssembler::encryptChunks/);
  assert.match(source('includes/UploadAssembler.php'), /CryptoManager::decryptTemporaryChunkStream/);
  assert.match(source('includes/UploadAssembler.php'), /CryptoManager::createWriter/);
  assert.doesNotMatch(finalizer, /__MIME_REJECTED__|validatedMime/);
  assert.match(source('includes/UploadAssembler.php'), /sha256/);
  assert.match(finalizer, /rename\(\$finalPart, \$finalPath\)/);
  assert.match(crypto, /class EncryptedFileWriter/);
  assert.match(source('config/schema.sql'), /mime_type VARCHAR\(127\)/);
  assert.match(source('config/schema.sql'), /risk_level ENUM\('normal', 'elevated'\)/);
  assert.match(source('config/schema.sql'), /sha256 CHAR\(64\)/);
  assert.match(source('config/migrations/20261207_upload_mime_type.sql'), /ADD COLUMN IF NOT EXISTS mime_type/);
  assert.match(source('config/migrations/20261215_upload_risk_sha.sql'), /information_schema/);
  assert.match(source('config/migrations/20261215_upload_risk_sha.sql'), /UPDATE files SET risk_level = 'elevated'/);
  assert.match(source('config/config.example.php'), /UPLOAD_MIN_FREE_BYTES/);
  assert.match(source('php/upload_chunk.php'), /disk_free_space\(TEMP_DIR\)/);
  assert.match(source('php/upload_chunk.php'), /\$minimumFree/);
  assert.match(source('includes/UploadAssembler.php'), /application\/octet-stream/);
});

test('la finalisation démarre dès le dernier morceau et le polling relance un worker détaché', () => {
  const chunk = source('php/upload_chunk.php');
  const progress = source('php/upload_progress.php');
  const dispatcher = source('includes/UploadFinalizer.php');
  const worker = source('php/maintenance/finalize_uploads.php');
  const init = source('config/init.php');
  assert.match(chunk, /UploadFinalizer::dispatch\(\$userId, \$fileId, \$fileSize\)/);
  assert.match(progress, /UploadFinalizer::dispatch\(\$userId, \$fileId/);
  assert.match(source('js/upload.js'), /PROGRESS_ENDPOINT/);
  assert.match(dispatcher, /UPLOAD_SYNC_FINALIZE_MAX_SIZE/);
  assert.match(dispatcher, /PHP_CLI_BINARY/);
  assert.match(dispatcher, /PHP_SAPI/);
  assert.match(dispatcher, /function_exists\('proc_open'\)/);
  assert.match(dispatcher, /function_exists\('exec'\)/);
  assert.match(worker, /CLOUDDROP_INTERNAL_FINALIZER/);
  assert.ok(worker.indexOf("define('CLOUDDROP_INTERNAL_FINALIZER'") < worker.indexOf("require_once __DIR__ . '/../../config/init.php'"));
  assert.match(worker, /\$paths\['lock'\]/);
  assert.match(init, /if \(PHP_SAPI !== 'cli'\) SiteControl::enforceRequestPolicy\(\)/);
  assert.match(source('config/config.example.php'), /UPLOAD_SYNC_FINALIZE_MAX_SIZE/);
});

test('les erreurs temporaires conservent les morceaux et exposent leur état', () => {
  const worker = source('php/maintenance/finalize_uploads.php');
  const dispatcher = source('includes/UploadFinalizer.php');
  const progress = source('php/upload_progress.php');
  const upload = source('js/upload.js');
  assert.match(worker, /retry_wait/);
  assert.match(worker, /UPLOAD_FINALIZE_MAX_ATTEMPTS/);
  const permanentFailureBlock = worker.slice(worker.indexOf('if ($permanent || $exhausted)'));
  assert.doesNotMatch(permanentFailureBlock, /UploadStorage::removeTransferFiles/);
  assert.match(worker, /UploadFinalizer::userMessage/);
  assert.match(dispatcher, /retry_after/);
  assert.match(dispatcher, /UPLOAD_LOG_FILE/);
  assert.match(progress, /'phase'/);
  assert.match(upload, /FINALIZE_IDLE_TIMEOUT_MS/);
  assert.match(upload, /Les morceaux sont conservés pendant 10 minutes/);
  assert.doesNotMatch(upload, /data\.state === 'failed'[\s\S]{0,240}forgetResumeTransfer/);
  assert.doesNotMatch(upload, /Date\.now\(\) - lastServerActivity[\s\S]{0,400}_cleanupRemote/);
});

test('le schéma requis vérifie MIME, niveau de risque et empreinte', () => {
  const schema = source('includes/UploadSchema.php');
  const chunk = source('php/upload_chunk.php');
  const migration = source('config/migrations/20261207_upload_mime_type.sql');
  assert.match(chunk, /UploadSchema::assertReady\(\)/);
  assert.match(schema, /information_schema\.COLUMNS/);
  assert.match(schema, /files\.mime_type/);
  assert.match(schema, /files\.risk_level/);
  assert.match(schema, /files\.sha256/);
  assert.match(source('bin/check_schema.php'), /UploadSchema::assertReady/);
  assert.match(migration, /ADD COLUMN IF NOT EXISTS mime_type/);
  assert.match(source('config/migrations/20261215_upload_risk_sha.sql'), /ADD COLUMN sha256 CHAR\(64\)/);
});

test('les téléchargements de blobs sont neutres et les aperçus vérifient MIME et extension', () => {
  const headers = source('includes/FileDownloadHeaders.php');
  const download = source('php/download_file.php');
  const sharedDownload = source('php/actions.php');
  const preview = source('php/preview_serve.php');
  const sharedPreview = source('php/share_preview.php');
  for (const controller of [download, sharedDownload]) {
    assert.match(controller, /FileDownloadHeaders::send/);
    assert.doesNotMatch(controller, /header\('Content-Type: '\s*\.\s*\$.*mime|mime_type.*Content-Type/i);
    assert.doesNotMatch(controller, /isForbiddenExtension/);
  }
  assert.match(headers, /Content-Type: application\/octet-stream/);
  assert.match(headers, /Content-Disposition: attachment/);
  assert.match(headers, /filename="/);
  assert.match(headers, /filename\*=UTF-8/);
  assert.doesNotMatch(headers, /X-Content-Type-Options: nosniff/);
  assert.match(source('.htaccess'), /Header always set X-Content-Type-Options "nosniff"/);
  assert.match(headers, /Content-Security-Policy: sandbox; default-src 'none'/);
  assert.match(headers, /Cross-Origin-Resource-Policy: same-origin/);
  assert.match(headers, /Cache-Control: private, no-store/);
  assert.match(preview, /previewMime\(\$extension, \(string\)\(\$file\['mime_type'\]/);
  assert.match(sharedPreview, /previewMime\(\$extension, \(string\)\(\$share\['mime_type'\]/);
  assert.match(preview, /Content-Security-Policy: sandbox; default-src 'none'/);
});

test('les fichiers à risque demandent confirmation et les liens peuvent être interdits par réglage admin', () => {
  const confirmation = source('includes/DownloadConfirmation.php');
  const endpoint = source('php/confirm_download.php');
  const fileDownload = source('php/download_file.php');
  const shareDownload = source('php/actions.php');
  const siteControl = source('includes/SiteControl.php');
  const adminSettings = source('admin/views/settings.php');
  assert.match(confirmation, /expires_at' => time\(\) \+ 300/);
  assert.match(endpoint, /Auth::validateCsrf/);
  assert.match(fileDownload, /DownloadConfirmation::valid/);
  assert.match(shareDownload, /DownloadConfirmation::valid/);
  assert.match(siteControl, /'block_elevated_share_links' => '0'/);
  assert.match(adminSettings, /block_elevated_share_links/);
  assert.match(source('php/share.php'), /data-unscanned-download/);
  assert.match(source('includes/ShareModal.php'), /shareRiskWarning/);
  assert.match(source('js/share-modal.js'), /CloudDropDialogs\.confirm/);
});

test('les scripts intégrés utilisent un nonce et aucun gestionnaire d’événement HTML', () => {
  const init = source('config/init.php');
  const ui = source('includes/Ui.php');
  const headers = source('.htaccess');
  assert.match(init, /script-src[^;]*'nonce-\{\$scriptNonce\}'/);
  assert.doesNotMatch(init, /script-src[^;]*unsafe-inline/);
  assert.doesNotMatch(headers, /Content-Security-Policy/);
  assert.match(ui, /function cspNonceAttribute/);
  assert.match(ui, /<script' \s*\. self::cspNonceAttribute\(\)/);
  for (const file of [
    'auth/login.php', 'auth/register.php', 'includes/SuperAdminPasswordModal.php', 'includes/ShareModal.php',
    'php/dashboard.php', 'php/download.php', 'php/preview.php', 'php/share.php', 'php/shares.php',
  ]) {
    const page = source(file);
    assert.doesNotMatch(page, /<script(?!\s+src=|<\?= Ui::cspNonceAttribute\(\) \?>)/i, file);
    assert.doesNotMatch(page, /\son(?:click|input|change|submit|load)\s*=/i);
  }
  assert.doesNotMatch(source('includes/SiteHeader.php'), /\sonclick\s*=/i);
  assert.doesNotMatch(source('auth/register.php'), /\soninput\s*=/i);
});

test('les limites d’authentification et de disque sont sérialisées entre travailleurs', () => {
  const lock = source('includes/DatabaseAdvisoryLock.php');
  const auth = source('includes/Auth.php');
  const share = source('php/share.php');
  const upload = source('php/upload_chunk.php');
  const budget = source('includes/UploadStorage.php');
  assert.match(lock, /GET_LOCK/);
  assert.match(lock, /RELEASE_LOCK/);
  assert.match(auth, /DatabaseAdvisoryLock::acquire/);
  assert.match(auth, /finally\s*\{\s*DatabaseAdvisoryLock::release/);
  assert.match(auth, /\$delayMicros = min\(2000000/);
  assert.match(share, /share-password:/);
  assert.match(upload, /upload:global-disk-reservation/);
  assert.match(upload, /globalTemporaryReserved/);
  assert.match(upload, /globalFinalReserved/);
  assert.match(upload, /sameVolume/);
  assert.match(upload, /UploadStorage::reservationBudget/);
  assert.match(budget, /function reservationBudget/);
});

test('les en-têtes HTTP communs ne sont définis qu’à une seule couche', () => {
  const apache = source('.htaccess');
  const init = source('config/init.php');
  assert.match(apache, /Header always set X-Content-Type-Options/);
  assert.match(apache, /Header always set X-Frame-Options/);
  assert.match(apache, /Header always set Permissions-Policy/);
  assert.doesNotMatch(apache, /Referrer-Policy/);
  assert.match(init, /Referrer-Policy: strict-origin-when-cross-origin/);
  for (const file of [
    'includes/JsonResponse.php', 'includes/FileDownloadHeaders.php', 'php/avatar.php',
    'php/preview_serve.php', 'php/share_preview.php', 'php/upload_chunk.php',
    'php/upload_cancel.php', 'php/upload_resume.php', 'php/upload_progress.php',
  ]) {
    assert.doesNotMatch(source(file), /header\(['"]X-(?:Content-Type-Options|Frame-Options):/);
  }
  assert.match(source('php/confirm_download.php'), /Referrer-Policy: no-referrer/);
});

test('les fichiers absents sont signalés sans suppression automatique', () => {
  const manager = source('includes/FileManager.php');
  const check = source('bin/check_storage.php');
  assert.match(manager, /public function isFileStored/);
  assert.match(manager, /public function auditStorage/);
  const audit = manager.slice(manager.indexOf('public function auditStorage'), manager.indexOf('public function canAccessFile'));
  assert.doesNotMatch(audit, /unlink\(/);
  assert.match(source('php/download.php'), /storage_available/);
  assert.match(source('php/dashboard.php'), /storage_available/);
  assert.match(source('index.php'), /storage_available/);
  assert.match(source('admin/views/files.php'), /storageAudit/);
  assert.match(check, /PHP_SAPI !== 'cli'/);
  assert.match(check, /auditStorage\(\)/);
  assert.match(check, /--purge-missing/);
  assert.match(check, /--confirm/);
  assert.match(check, /UPDATE files SET deleted_at = NOW\(\), deleted_by = NULL/);
  assert.match(check, /exit\(\$audit\['missing'\] === \[\] \? 0 : 2\)/);
});

test('la connexion Google vérifie le flux OIDC et lie les comptes après réauthentification', () => {
  const oauth = source('includes/GoogleOAuth.php');
  const start = source('auth/google_start.php');
  const callback = source('auth/google_callback.php');
  const profile = source('php/profile.php');
  const schema = source('config/migrations/20261215_google_oauth_accounts.sql');
  assert.match(oauth, /code_challenge_method'\s*=>\s*'S256'/);
  assert.match(oauth, /hash_equals\(\$pending\['state'\], \$state\)/);
  assert.match(oauth, /pendingCallbackMode/);
  assert.match(oauth, /array_slice\(\$pendingFlows, -5/);
  assert.match(oauth, /authorizationRedirectPage\(string \$authorizationUrl\)/);
  assert.match(oauth, /http-equiv="refresh"/);
  assert.match(oauth, /accounts\.google\.com/);
  assert.match(oauth, /enablePasswordAuth\(int \$userId, array \$claims, string \$passwordHash\)/);
  assert.match(oauth, /function unlinkAccount\(int \$userId\)/);
  assert.match(oauth, /hash_equals\(\$expectedNonce, \$claims\['nonce'\]\)/);
  assert.match(oauth, /openssl_verify\(/);
  assert.match(oauth, /\$claims\['iss'\]/);
  assert.match(oauth, /\$claims\['aud'\]/);
  assert.match(oauth, /\$claims\['exp'\]/);
  assert.match(oauth, /email_verified/);
  assert.match(oauth, /\$claims\['name'\]/);
  assert.match(oauth, /Avatar::importGooglePhoto\(\$claims\['picture'\]\)/);
  assert.match(oauth, /uniquePseudo\(\$db, \$pseudoBase\)/);
  assert.match(oauth, /\$_SESSION\['username'\] = \$pseudo/);
  assert.match(oauth, /USERINFO_ENDPOINT/);
  assert.match(oauth, /hash_equals\(\$expectedSubject, \$profile\['sub'\]\)/);
  assert.doesNotMatch(oauth, /tokeninfo\.googleapis\.com/);
  assert.doesNotMatch(oauth, /\$_SESSION[^\n]*(access_token|refresh_token)/i);
  assert.match(start, /Auth::validateCsrf/);
  assert.match(start, /Auth::verifyCurrentPassword/);
  assert.match(start, /authorizationUrl\('link'/);
  assert.match(start, /redirectToAuthorization\(\$authorizationUrl\)/);
  assert.match(callback, /Auth::refreshSession\(\)/);
  assert.match(callback, /Auth::establishSession\(\$user\)/);
  assert.match(callback, /pendingCallbackMode\(\) \?\? 'login'/);
  assert.match(callback, /Le retour de Google n’a pas pu être vérifié/);
  assert.match(callback, /mode === 'password'/);
  assert.match(callback, /enablePasswordAuth\(\$userId, \$claims, \$passwordHash\)/);
  assert.match(profile, /start_google_password_setup/);
  assert.match(profile, /GoogleOAuth::authorizationUrl\('password', \$userId, \$passwordHash\)/);
  assert.match(profile, /GoogleOAuth::redirectToAuthorization\(\$authorizationUrl\)/);
  assert.match(profile, /GoogleOAuth::unlinkAccount\(\$userId\)/);
  assert.match(profile, /value="unlink_google"/);
  assert.match(profile, /target="_self" data-oauth-submit/);
  assert.match(callback, /Referrer-Policy: no-referrer/);
  assert.match(schema, /password_auth_enabled TINYINT\(1\) NOT NULL DEFAULT 1/);
  assert.match(schema, /UNIQUE KEY uq_oauth_provider_subject/);
  const avatar = source('includes/Avatar.php');
  assert.match(avatar, /str_ends_with\(\$host, '\.googleusercontent\.com'\)/);
  assert.match(avatar, /CURLOPT_FOLLOWLOCATION\s*=>\s*false/);
  assert.match(avatar, /MAX_BYTES/);
  assert.match(avatar, /getimagesizefromstring/);
  assert.match(source('auth/login.php'), /GoogleOAuth::isConfigured\(\)/);
  assert.match(source('auth/register.php'), /GoogleOAuth::isConfigured\(\)/);
});

test('la suppression autonome demande une confirmation forte et nettoie les données liées', () => {
  const profile = source('php/profile.php');
  const deletion = source('includes/AccountDeletion.php');
  const callback = source('auth/google_callback.php');
  const auth = source('includes/Auth.php');
  assert.match(profile, /Auth::validateCsrf/);
  assert.match(profile, /AccountDeletion::CONFIRMATION_PHRASE/);
  assert.match(profile, /trim\(\$_POST\['confirmation'\]\)/);
  assert.match(profile, /strtoupper\(\$confirmation\)/);
  assert.doesNotMatch(profile, /name="confirmation"[^>]*pattern=/);
  assert.match(profile, /Auth::verifyCurrentPassword/);
  assert.match(profile, /authorizationUrl\('delete'/);
  assert.match(profile, /Supprimer définitivement mon compte/);
  assert.match(deletion, /role'] === 'super_admin'/);
  assert.match(deletion, /stageUserFilesForDeletion\(\$userId\)/);
  assert.match(deletion, /restoreStagedUserFiles\(\$stagedFiles\)/);
  assert.match(deletion, /purgeStagedUserFiles\(\$stagedFiles\)/);
  assert.match(deletion, /removeUserFilesFromDisk\(\$userId\)/);
  assert.match(deletion, /DELETE FROM share_access_log/);
  assert.match(deletion, /DELETE FROM share_password_attempts/);
  assert.match(deletion, /DELETE FROM shares/);
  assert.match(deletion, /DELETE FROM folder_shares/);
  assert.match(source('config/schema.sql'), /ON DELETE CASCADE/);
  assert.match(deletion, /UPDATE files SET folder_id = 0/);
  assert.match(deletion, /DELETE FROM activity_log/);
  assert.match(deletion, /DELETE FROM users/);
  assert.match(callback, /identityBelongsToUser\(\$userId, \$claims\)/);
  assert.match(callback, /AccountDeletion::delete\(\$userId\)/);
  assert.match(callback, /Choisissez le même compte Google que celui lié à CloudDrop/);
  assert.match(callback, /transfert est en cours/);
  assert.match(profile, /Choisissez le même compte Google que celui déjà lié à CloudDrop/);
  assert.match(auth, /logoutAfterAccountDeletion/);
  assert.match(source('admin/index.php'), /AccountDeletion::delete\(\$uid\)/);
});
