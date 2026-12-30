<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/WebPush.php';

require_login();
header('Content-Type: application/json; charset=utf-8');

$u = current_user();
$userId = (int) $u['id'];
$action = $_GET['action'] ?? ($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'vapid_key') {
    try {
        $keys = PushHelper::getVapidKeys();
        echo json_encode(['ok' => true, 'publicKey' => $keys['publicKey']]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Gagal memuat kunci VAPID.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw ?: '{}', true) ?: [];
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['csrf_token'] ?? '');
if (!hash_equals(csrf_token(), (string) $token)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'CSRF token tidak valid.']);
    exit;
}

$action = $body['action'] ?? $action;

if ($action === 'subscribe') {
    $sub = $body['subscription'] ?? [];
    $endpoint = trim((string) ($sub['endpoint'] ?? ''));
    $p256dh   = trim((string) ($sub['keys']['p256dh'] ?? ''));
    $authKey  = trim((string) ($sub['keys']['auth'] ?? ''));
    if ($endpoint === '' || $p256dh === '' || $authKey === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Data subscription tidak lengkap.']);
        exit;
    }
    PushHelper::subscribe($userId, $endpoint, $p256dh, $authKey, $_SERVER['HTTP_USER_AGENT'] ?? '');
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'unsubscribe') {
    $endpoint = trim((string) ($body['endpoint'] ?? ''));
    if ($endpoint !== '') {
        PushHelper::unsubscribe($userId, $endpoint);
    }
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'test') {
    $sent = PushHelper::sendToUser($userId, [
        'title' => 'Notifikasi HRIS Aktif',
        'body'  => 'Perangkat ini akan menerima pemberitahuan saat ada pengumuman baru.',
        'url'   => url('modules/announcements/index.php'),
        'tag'   => 'hris-test-' . time(),
    ]);
    echo json_encode(['ok' => true, 'sent' => $sent]);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Aksi tidak dikenal.']);
