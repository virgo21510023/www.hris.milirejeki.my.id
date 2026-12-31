<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$periodId = (int) ($_GET['period_id'] ?? 0);
if ($periodId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'period_id tidak valid']);
    exit;
}

$pdo = db();
$stP = $pdo->prepare('SELECT id, status FROM payroll_periods WHERE id = ? LIMIT 1');
$stP->execute([$periodId]);
$period = $stP->fetch();
if (!$period) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Periode tidak ditemukan']);
    exit;
}

$st = $pdo->prepare(
    'SELECT p.id, p.email_status, p.sent_at, e.email
       FROM payrolls p
       JOIN employees e ON e.id = p.employee_id
      WHERE p.period_id = ?'
);
$st->execute([$periodId]);
$rows = $st->fetchAll();

$total = count($rows);
$withEmail = 0;
$sent = 0;
$pending = 0;
$failed = 0;
$items = [];

foreach ($rows as $r) {
    $hasEmail = trim((string) ($r['email'] ?? '')) !== '';
    if ($hasEmail) {
        $withEmail++;
    }
    $status = (string) $r['email_status'];
    if ($status === 'sent') {
        $sent++;
    } elseif ($status === 'failed') {
        $failed++;
    } elseif ($hasEmail) {
        $pending++;
    }
    $items[(string) $r['id']] = [
        'status'  => $status,
        'sent_at' => $r['sent_at'] ? date('d/m H:i', strtotime((string) $r['sent_at'])) : null,
    ];
}

$done = $sent + $failed;
$denom = $withEmail > 0 ? $withEmail : max(1, $total);
$percent = (int) min(100, round(($done / $denom) * 100));

echo json_encode([
    'ok'            => true,
    'period_id'     => $periodId,
    'period_status' => $period['status'],
    'total'         => $total,
    'with_email'    => $withEmail,
    'sent'          => $sent,
    'pending'       => $pending,
    'failed'        => $failed,
    'done'          => $done,
    'percent'       => $percent,
    'updated_at'    => date('H:i:s'),
    'items'         => $items,
]);
