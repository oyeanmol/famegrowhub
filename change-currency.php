<?php
require_once __DIR__ . '/includes/functions.php';

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}

$user = current_local_user();
if ($user === null || empty($user['id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Authentication required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !verify_csrf_token($_POST['_csrf'] ?? '')) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Invalid request.']);
    exit;
}

$currencies = get_supported_currencies();
$req = strtoupper(trim((string) ($_POST['currency'] ?? '')));
if (!isset($currencies[$req])) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => 'Unsupported currency.']);
    exit;
}

$_SESSION['currency'] = $req;
echo json_encode(['status' => 'success', 'currency' => $req]);
