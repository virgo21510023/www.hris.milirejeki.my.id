<?php
/**
 * Endpoint AJAX Detail Harian (GET) & Edit Manual Absensi (POST khusus Admin DC).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc', 'spv', 'admin_cabang');
require_once __DIR__ . '/AttendanceHelper.php';

$pdo     = db();
$u       = current_user();
$isAdmin = $u['role'] === 'admin_dc';
AttendanceHelper::ensureSchema($pdo);

header('Content-Type: application/json; charset=utf-8');

/* ---------- POST: Koreksi / Edit Manual (Khusus Admin DC) ---------- */
if (is_post()) {
    if (!$isAdmin) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Hanya Admin DC yang dapat mengoreksi absensi.']);
        exit;
    }
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['_csrf'] ?? '', $token)) {
        http_response_code(419);
        echo json_encode(['ok' => false, 'message' => 'Sesi kedaluwarsa. Muat ulang halaman.']);
        exit;
    }

    $empId    = (int) input('employee_id', 0);
    $workDate = (string) input('work_date');
    $clockIn  = AttendanceHelper::normalizeTime((string) input('clock_in'));
    $clockOut = AttendanceHelper::normalizeTime((string) input('clock_out'));
    $status   = (string) input('status');
    $notes    = mb_substr((string) input('notes'), 0, 255);

    $validStatuses = ['hadir', 'terlambat', 'tidak_lengkap', 'izin', 'sakit', 'cuti', 'alpa', 'libur'];
    if ($empId <= 0 || !valid_date($workDate) || !in_array($status, $validStatuses, true)) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'message' => 'Data koreksi tidak valid.']);
        exit;
    }

    // Hitung late & early jika ada jam masuk/pulang
    $stS = $pdo->prepare('SELECT shift_name FROM schedules WHERE employee_id = ? AND work_date = ? LIMIT 1');
    $stS->execute([$empId, $workDate]);
    $shiftName = $stS->fetchColumn() ?: null;
    [$shiftIn, $shiftOut] = AttendanceHelper::resolveShiftHours($shiftName, '08:00', '16:00');
    $eval = AttendanceHelper::evaluate($clockIn, $clockOut, $shiftIn, $shiftOut, 5);
    $late  = in_array($status, ['hadir', 'terlambat'], true) ? $eval['late_minutes'] : 0;
    $early = in_array($status, ['hadir', 'terlambat'], true) ? $eval['early_leave_minutes'] : 0;

    $pdo->prepare(
        'INSERT INTO attendances (employee_id, work_date, clock_in, clock_out, late_minutes, early_leave_minutes, status, source_file, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           clock_in = VALUES(clock_in),
           clock_out = VALUES(clock_out),
           late_minutes = VALUES(late_minutes),
           early_leave_minutes = VALUES(early_leave_minutes),
           status = VALUES(status),
           notes = VALUES(notes)'
    )->execute([$empId, $workDate, $clockIn, $clockOut, $late, $early, $status, 'manual:' . $u['username'], $notes !== '' ? $notes : null]);

    write_log('attendance', "MANUAL_EDIT emp={$empId} date={$workDate} status={$status} by={$u['username']} note={$notes}");
    echo json_encode(['ok' => true, 'message' => 'Koreksi absensi berhasil disimpan.']);
    exit;
}

/* ---------- GET: Detail Harian 1 Bulan ---------- */
$empId = (int) input('employee_id', 0);
$month = max(1, min(12, (int) input('month', date('n'))));
$year  = max(2020, min(2035, (int) input('year', date('Y'))));

$stE = $pdo->prepare('SELECT e.id, e.nik, e.full_name, e.origin_branch_id, b.name AS branch_name FROM employees e LEFT JOIN branches b ON b.id = e.origin_branch_id WHERE e.id = ?');
$stE->execute([$empId]);
$emp = $stE->fetch();
if (!$emp) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Karyawan tidak ditemukan.']);
    exit;
}
if (!$isAdmin && !user_can_access_branch((int) $emp['origin_branch_id'], $u)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Akses ditolak.']);
    exit;
}

$start = sprintf('%04d-%02d-01', $year, $month);
$end   = date('Y-m-t', strtotime($start));
$today = date('Y-m-d');

// 1. Attendances
$attMap = [];
$stA = $pdo->prepare('SELECT * FROM attendances WHERE employee_id = ? AND work_date BETWEEN ? AND ?');
$stA->execute([$empId, $start, $end]);
foreach ($stA->fetchAll() as $a) {
    $attMap[$a['work_date']] = $a;
}

// 2. Approved Leave Requests
$leaveMap = [];
$stL = $pdo->prepare("SELECT type, start_date, end_date, reason FROM leave_requests WHERE employee_id = ? AND status = 'disetujui' AND start_date <= ? AND end_date >= ?");
$stL->execute([$empId, $end, $start]);
foreach ($stL->fetchAll() as $l) {
    $d1 = max(strtotime($start), strtotime($l['start_date']));
    $d2 = min(strtotime($end), strtotime($l['end_date']));
    for ($d = $d1; $d <= $d2; $d = strtotime('+1 day', $d)) {
        $leaveMap[date('Y-m-d', $d)] = $l;
    }
}

// 3. Schedules
$schMap = [];
$stS = $pdo->prepare('SELECT s.*, b.name AS assigned_name FROM schedules s LEFT JOIN branches b ON b.id = s.assigned_branch_id WHERE s.employee_id = ? AND s.work_date BETWEEN ? AND ?');
$stS->execute([$empId, $start, $end]);
foreach ($stS->fetchAll() as $s) {
    $schMap[$s['work_date']] = $s;
}

$days = [];
for ($d = strtotime($start); $d <= strtotime($end); $d = strtotime('+1 day', $d)) {
    $dt  = date('Y-m-d', $d);
    $att = $attMap[$dt] ?? null;
    $lv  = $leaveMap[$dt] ?? null;
    $sch = $schMap[$dt] ?? null;

    if ($att) {
        $status = $att['status'];
    } elseif ($lv) {
        $status = $lv['type'];
    } elseif ($sch && strcasecmp($sch['shift_name'], 'Libur') === 0) {
        $status = 'libur';
    } elseif ($sch && $dt <= $today) {
        $status = 'alpa';
    } else {
        $status = '';
    }

    $days[] = [
        'date'        => $dt,
        'date_label'  => tgl_id($dt, true),
        'clock_in'    => $att && $att['clock_in'] ? substr($att['clock_in'], 0, 5) : '',
        'clock_out'   => $att && $att['clock_out'] ? substr($att['clock_out'], 0, 5) : '',
        'late'        => $att ? (int) $att['late_minutes'] : 0,
        'status'      => $status,
        'shift'       => $sch['shift_name'] ?? '',
        'bko_branch'  => ($sch && (int) $sch['is_bko'] === 1) ? ($sch['assigned_name'] ?? '') : '',
        'leave_note'  => $lv ? (ucfirst($lv['type']) . ': ' . ($lv['reason'] ?? '')) : '',
        'notes'       => $att['notes'] ?? '',
    ];
}

echo json_encode([
    'ok'       => true,
    'employee' => ['id' => (int) $emp['id'], 'full_name' => $emp['full_name'], 'nik' => $emp['nik'], 'branch' => $emp['branch_name'] ?? '-'],
    'days'     => $days,
], JSON_UNESCAPED_UNICODE);
