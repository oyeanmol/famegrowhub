<?php
/**
 * Session heartbeat endpoint expected by frontend layouts.js (every 60s).
 * Prevents 404 error-triggered page reload loops while preserving session checks.
 */

require_once __DIR__ . '/includes/functions.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

$user = current_local_user();
if ($user === null || empty($user['id'])) {
    http_response_code(401);
    echo '{"authenticated":false}';
    exit;
}

$record = get_user_record((int) $user['id']);
if ($record === null || ($record['status'] ?? 'active') === 'suspended') {
    $_SESSION = [];
    http_response_code(401);
    echo '{"authenticated":false}';
    exit;
}

http_response_code(200);
echo '{"authenticated":true}';
