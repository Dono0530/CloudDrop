<?php
require_once __DIR__ . '/../config/init.php';
require_once __DIR__ . '/../includes/Auth.php';

Auth::requireLogin();
$uploadsDisabled = !Auth::isAdmin()
    && (SiteControl::settings()['uploads_disabled'] ?? '0') === '1';

JsonResponse::success(['uploads_disabled' => $uploadsDisabled]);
