<?php
/**
 * HANDLER D'ACTIONS POST
 */
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

require_once __DIR__ . '/../includes/FileManager.php';
require_once __DIR__ . '/../includes/FileStream.php';
require_once __DIR__ . '/../includes/FileDownloadHeaders.php';
require_once __DIR__ . '/../includes/DownloadConfirmation.php';
$fm = new FileManager();

// Téléchargement public par lien avec prise en charge des reprises Range.
if (isset($_GET['share'])) {
    header('Referrer-Policy: no-referrer');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !is_string($_GET['share'])
        || !preg_match('/^[a-f0-9]{64}$/i', $_GET['share'])) {
        render_error_page(404);
    }
    $token = $_GET['share'];
    $share = $fm->getShareByToken($token);
    if (!$share) render_error_page(404);

    $file = $fm->getFileById((int)$share['file_id']);
    if (!$file) render_error_page(404);
    if (SiteControl::settings()['block_elevated_share_links'] === '1' && ($file['risk_level'] ?? 'normal') === 'elevated') render_error_page(404);

    if (!ShareAccess::allowed($share)) {
        render_error_page(403);
    }

    $isOwner = Auth::isLoggedIn() && (int)$file['user_id'] === (int)$_SESSION['user_id'];
    $confirmation = is_string($_GET['confirm'] ?? null) ? $_GET['confirm'] : '';
    if (($file['risk_level'] ?? 'normal') === 'elevated' && !$isOwner
        && !DownloadConfirmation::valid($confirmation, 'share', $token)) {
        header('Location: /php/confirm_download.php?share=' . rawurlencode($token), true, 303);
        exit;
    }

    try {
        $filePath = FileStream::resolvePath($file);
        $fileSize = FileStream::plainSize($file, $filePath);
    } catch (Throwable) {
        render_error_page(404);
    }
    $startByte = 0;
    $endByte = max(0, $fileSize - 1);
    $status = 200;
    $rangeHeader = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
    if ($rangeHeader !== '') {
        if (!preg_match('/^bytes=(\\d*)-(\\d*)$/D', $rangeHeader, $range)
            || ($range[1] === '' && $range[2] === '')) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            exit;
        }
        if ($range[1] === '') {
            $suffixLength = (int)$range[2];
            if ($suffixLength <= 0 || $fileSize === 0) {
                http_response_code(416);
                header('Content-Range: bytes */' . $fileSize);
                exit;
            }
            $startByte = max(0, $fileSize - $suffixLength);
            $endByte = $fileSize - 1;
        } else {
            $startByte = (int)$range[1];
            $endByte = $range[2] === '' ? $fileSize - 1 : min((int)$range[2], $fileSize - 1);
        }
        if ($fileSize === 0 || $startByte >= $fileSize || $endByte < $startByte) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            exit;
        }
        $status = 206;
    }

    $shareId = (int)$share['id'];
    $attempts = $_SESSION['share_download_attempts'][$shareId] ?? [];
    if (!is_array($attempts)) $attempts = [];
    foreach ($attempts as $knownId => $knownAttempt) {
        if (!is_array($knownAttempt) || (int)($knownAttempt['expires_at'] ?? 0) <= time()) {
            unset($attempts[$knownId]);
        }
    }
    $downloadId = is_string($_GET['dl'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $_GET['dl'])
        ? $_GET['dl'] : '';
    $attempt = $downloadId !== '' ? ($attempts[$downloadId] ?? null) : null;
    if (!is_array($attempt)) {
        $downloadId = bin2hex(random_bytes(16));
        $attempts[$downloadId] = ['counted' => false, 'completed' => false, 'expires_at' => time() + 86400];
        if (count($attempts) > 8) $attempts = array_slice($attempts, -8, null, true);
        $_SESSION['share_download_attempts'][$shareId] = $attempts;
        $redirect = '/php/actions.php?' . http_build_query(array_filter([
            'share' => $token,
            'dl' => $downloadId,
            'confirm' => $confirmation !== '' ? $confirmation : null,
        ], static fn($value): bool => $value !== null));
        header('Cache-Control: no-store');
        header('Location: ' . $redirect, true, 307);
        exit;
    }
    if (!empty($attempt['completed'])) render_error_page(410);

    if (empty($attempt['counted'])) {
        if (!$fm->recordShareDownload(
            $shareId,
            clouddrop_client_ip(),
            (string)($_SERVER['HTTP_USER_AGENT'] ?? '')
        )) {
            render_error_page(410);
        }
        $attempt['counted'] = true;
    }
    $attempt['expires_at'] = time() + 86400;
    $_SESSION['share_download_attempts'][$shareId][$downloadId] = $attempt;

    $length = $fileSize === 0 ? 0 : $endByte - $startByte + 1;
    if ($status === 206) {
        http_response_code(206);
        header('Content-Range: bytes ' . $startByte . '-' . $endByte . '/' . $fileSize);
    }
    FileDownloadHeaders::send((string)$file['original_name']);
    header('Content-Length: ' . $length);
    header('Accept-Ranges: bytes');

    $sent = false;
    try {
        $output = fopen('php://output', 'wb');
        if ($output === false) throw new RuntimeException('Sortie HTTP inaccessible.');
        $sent = FileStream::streamRange($file, $filePath, $startByte, $endByte, $output) === $length;
        fclose($output);
    } catch (Throwable $e) {
        error_log('CloudDrop shared encrypted download failed: ' . $e->getMessage());
    }
    if ($sent && connection_aborted() === 0) {
        $_SESSION['share_download_attempts'][$shareId][$downloadId]['completed'] = true;
    }
    exit;
}

// Actions POST nécessitent une connexion
Auth::requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: /php/dashboard.php'); exit; }
if (!Auth::validateCsrf($_POST[CSRF_TOKEN_NAME] ?? '')) {
    if (isset($_POST['ajax'])) JsonResponse::error('CSRF invalide', 403);
    render_error_page(403);
}

$action = $_POST['action'] ?? '';
$redirect = '/php/dashboard.php';
$referer = $_SERVER['HTTP_REFERER'] ?? '';
$refererParts = $referer !== '' ? parse_url($referer) : false;
if (is_array($refererParts) && isset($refererParts['path'])) {
    $refererPath = $refererParts['path'];
    $refererQuery = $refererParts['query'] ?? '';
    if (in_array($refererPath, ['/php/dashboard.php', '/php/download.php', '/php/shares.php'], true)
        && strpbrk($refererPath . $refererQuery, "\r\n") === false) {
        $redirect = $refererPath;
        if ($refererQuery !== '') $redirect .= '?' . $refererQuery;
    }
}

switch ($action) {
    case 'delete_file':
        try {
            $fm->deleteFile((int)($_POST['file_id'] ?? 0), $_SESSION['user_id']);
            Ui::setFlash('success', 'Fichier supprimé.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;
    case 'rename_file':
        try {
            $fm->renameFile((int)($_POST['file_id'] ?? 0), $_POST['new_name'] ?? '', (int)$_SESSION['user_id']);
            Ui::setFlash('success', 'Fichier renommé.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    case 'create_share':
        header('Content-Type: application/json');
        try {
            $downloadLimitInput = $_POST['download_limit'] ?? '';
            $downloadLimit = $downloadLimitInput === '' ? null : (int)$downloadLimitInput;
            $share = $fm->createShare(
                (int)($_POST['file_id'] ?? 0),
                (int)$_SESSION['user_id'],
                (int)($_POST['expiry_hours'] ?? 24),
                false,
                (string)($_POST['share_password'] ?? ''),
                $downloadLimit,
                is_string($_POST['custom_expiry_at'] ?? null) ? $_POST['custom_expiry_at'] : null
            );
            $url = '/php/share.php?token=' . rawurlencode($share['token']);
            JsonResponse::success(['url' => $url, 'token' => $share['token'], 'expires_at' => $share['expires_at']]);
        } catch (Exception $e) { JsonResponse::error(Ui::actionError($e)); }

    case 'update_share_settings':
        try {
            $downloadLimitInput = $_POST['download_limit'] ?? '';
            $downloadLimit = $downloadLimitInput === '' ? null : (int)$downloadLimitInput;
            $fm->updateShareSettings(
                (int)($_POST['share_id'] ?? 0),
                (int)$_SESSION['user_id'],
                (string)($_POST['share_password'] ?? ''),
                ($_POST['remove_password'] ?? '') === '1',
                $downloadLimit
            );
            Ui::setFlash('success', 'Protection du lien mise à jour.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: /php/shares.php'); exit;

    case 'update_share_expiry':
        try {
            $fm->updateShareExpiry(
                (int)($_POST['share_id'] ?? 0),
                (int)$_SESSION['user_id'],
                (int)($_POST['expiry_hours'] ?? 0),
                is_string($_POST['custom_expiry_at'] ?? null) ? $_POST['custom_expiry_at'] : null
            );
            Ui::setFlash('success', 'Durée du lien mise à jour.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: /php/shares.php'); exit;

    case 'delete_share':
        try {
            $fm->deleteShare((int)($_POST['share_id'] ?? 0), (int)$_SESSION['user_id']);
            Ui::setFlash('success', 'Lien de partage supprimé.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: /php/shares.php'); exit;

    case 'create_folder':
        try {
            $parentId = max(0, (int)($_POST['parent_id'] ?? 0));
            $fm->createFolder(trim((string)($_POST['folder_name'] ?? '')), (int)$_SESSION['user_id'], $parentId);
            Ui::setFlash('success', 'Dossier créé.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    case 'create_folder_share':
        try {
            $recipients = $_POST['recipient_pseudos'] ?? [];
            if (!is_array($recipients)) $recipients = [];
            if ($recipients === [] && isset($_POST['recipient_pseudo'])) $recipients[] = (string)$_POST['recipient_pseudo'];
            $sharedCount = $fm->createFolderShares(
                (int)($_POST['folder_id'] ?? 0),
                (int)$_SESSION['user_id'],
                $recipients,
                (string)($_POST['permission'] ?? ''),
                false
            );
            Ui::setFlash('success', $sharedCount . ' compte(s) ajouté(s) au partage.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    case 'update_folder_share':
        try {
            $fm->updateFolderShare(
                (int)($_POST['share_id'] ?? 0),
                (int)$_SESSION['user_id'],
                (string)($_POST['permission'] ?? ''),
                false
            );
            Ui::setFlash('success', 'Droits du dossier mis à jour.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    case 'delete_folder_share':
        try {
            $fm->deleteFolderShare((int)($_POST['share_id'] ?? 0), (int)$_SESSION['user_id']);
            Ui::setFlash('success', 'Accès au dossier révoqué.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    case 'leave_folder_share':
        try {
            $fm->leaveFolderShare((int)($_POST['share_id'] ?? 0), (int)$_SESSION['user_id']);
            Ui::setFlash('success', 'Dossier retiré de vos partages.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: /php/shares.php?view=folders'); exit;

    case 'delete_folder':
        try {
            $fm->deleteFolder((int)($_POST['folder_id'] ?? 0), (int)$_SESSION['user_id']);
            Ui::setFlash('success', 'Dossier supprimé.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    case 'move_file':
        try {
            $fm->moveFile(
                (int)($_POST['file_id'] ?? 0),
                (int)($_POST['target_folder'] ?? 0),
                $_SESSION['user_id'],
                false
            );
            Ui::setFlash('success', 'Fichier déplacé.');
        } catch (Exception $e) { Ui::setFlash('error', Ui::actionError($e)); }
        header('Location: ' . $redirect); exit;

    default:
        Ui::setFlash('error', 'Action inconnue.');
        header('Location: ' . $redirect); exit;
}
