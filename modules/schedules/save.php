<?php
/**
 * Handler POST / AJAX untuk Modul Jadwal & Perbantuan (BKO).
 * Aksi: save (simpan/update 1 jadwal), delete (hapus 1 jadwal), copy_prev_week (salin pola minggu lalu).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';
require_role('admin_dc', 'spv', 'admin_cabang');

if (!is_post()) {
    redirect('modules/schedules/index.php');
}

$isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
    || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

function json_response(array $payload, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// Validasi CSRF (support JSON error untuk AJAX)
$token = $_POST['_csrf'] ?? '';
if (!is_string($token) || !hash_equals($_SESSION['_csrf'] ?? '', $token)) {
    if ($isAjax) {
        json_response(['ok' => false, 'message' => 'Sesi formulir kedaluwarsa. Muat ulang halaman.'], 419);
    }
    verify_csrf();
}

$pdo     = db();
$u       = current_user();
$isAdmin = $u['role'] === 'admin_dc';
$isAdminCabang = $u['role'] === 'admin_cabang'; // dikunci ke cabang sendiri & tidak boleh mengatur BKO lintas cabang
$action  = (string) input('action', 'save');
$backUrl = (string) input('back_url', 'modules/schedules/index.php');
if (!str_starts_with($backUrl, 'modules/schedules/')) {
    $backUrl = 'modules/schedules/index.php';
}

/* =====================================================================
   1. SIMPAN / UPDATE JADWAL
   ===================================================================== */
if ($action === 'save') {
    $empId    = (int) input('employee_id', 0);
    $workDate = (string) input('work_date');
    $shift    = (string) input('shift_name');
    $branchId = (int) input('assigned_branch_id', 0);
    $notes    = (string) input('notes');

    if ($empId <= 0 || !valid_date($workDate) || $shift === '') {
        $msg = 'Data jadwal tidak lengkap atau tanggal tidak valid.';
        if ($isAjax) json_response(['ok' => false, 'message' => $msg], 422);
        flash('danger', $msg);
        redirect($backUrl);
    }
    if (mb_strlen($shift) > 50 || mb_strlen($notes) > 255) {
        $msg = 'Nama shift maks. 50 karakter dan catatan maks. 255 karakter.';
        if ($isAjax) json_response(['ok' => false, 'message' => $msg], 422);
        flash('danger', $msg);
        redirect($backUrl);
    }

    $st = $pdo->prepare('SELECT id, full_name, origin_branch_id FROM employees WHERE id = ?');
    $st->execute([$empId]);
    $emp = $st->fetch();
    if (!$emp) {
        $msg = 'Karyawan tidak ditemukan.';
        if ($isAjax) json_response(['ok' => false, 'message' => $msg], 404);
        flash('danger', $msg);
        redirect($backUrl);
    }

    // SPV hanya boleh mengatur karyawan di cabangnya & tidak boleh menugaskan ke cabang lain (BKO khusus Admin DC)
    if (!$isAdmin) {
        if ((int) $emp['origin_branch_id'] !== (int) $u['branch_id']) {
            $msg = 'Anda hanya dapat mengatur jadwal karyawan cabang Anda.';
            if ($isAjax) json_response(['ok' => false, 'message' => $msg], 403);
            flash('danger', $msg);
            redirect($backUrl);
        }
        $branchId = (int) $u['branch_id'];
        if ($isAdminCabang) {
            // Jadwal BKO lintas cabang hanya boleh diubah SPV / Admin DC
            $stBko = $pdo->prepare('SELECT is_bko FROM schedules WHERE employee_id = ? AND work_date = ?');
            $stBko->execute([$empId, $workDate]);
            if ((int) $stBko->fetchColumn() === 1) {
                $msg = 'Jadwal perbantuan (BKO) hanya dapat diubah oleh SPV atau Admin DC.';
                if ($isAjax) json_response(['ok' => false, 'message' => $msg], 403);
                flash('danger', $msg);
                redirect($backUrl);
            }
        }
    } elseif ($branchId <= 0) {
        $branchId = (int) ($emp['origin_branch_id'] ?? 0);
    }

    // Jika shift Libur, is_bko selalu 0 dan cabang tugas = cabang asal
    $isLibur = strcasecmp($shift, 'Libur') === 0;
    if ($isLibur) {
        $branchId = (int) ($emp['origin_branch_id'] ?? $branchId);
        $isBko    = 0;
    } else {
        $isBko = ($branchId > 0 && $emp['origin_branch_id'] !== null && $branchId !== (int) $emp['origin_branch_id']) ? 1 : 0;
    }

    $assignedBranchName = null;
    if ($branchId > 0) {
        $stB = $pdo->prepare('SELECT name FROM branches WHERE id = ?');
        $stB->execute([$branchId]);
        $assignedBranchName = $stB->fetchColumn() ?: null;
        if ($assignedBranchName === null) {
            $msg = 'Cabang tugas tidak valid.';
            if ($isAjax) json_response(['ok' => false, 'message' => $msg], 422);
            flash('danger', $msg);
            redirect($backUrl);
        }
    }

    $pdo->prepare(
        'INSERT INTO schedules (employee_id, work_date, shift_name, assigned_branch_id, is_bko, notes)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           shift_name = VALUES(shift_name),
           assigned_branch_id = VALUES(assigned_branch_id),
           is_bko = VALUES(is_bko),
           notes = VALUES(notes)'
    )->execute([$empId, $workDate, $shift, $branchId ?: null, $isBko, $notes !== '' ? $notes : null]);

    write_log('schedule', "SAVE emp={$empId} date={$workDate} shift={$shift} branch={$branchId} bko={$isBko} by={$u['username']}");

    if ($isAjax) {
        json_response([
            'ok'      => true,
            'message' => 'Jadwal berhasil disimpan.',
            'data'    => [
                'employee_id'          => $empId,
                'work_date'            => $workDate,
                'shift_name'           => $shift,
                'assigned_branch_id'   => $branchId,
                'assigned_branch_name' => $assignedBranchName,
                'is_bko'               => $isBko,
                'notes'                => $notes,
            ],
        ]);
    }
    flash('success', 'Jadwal ' . $emp['full_name'] . ' (' . tgl_id($workDate, true) . ') berhasil disimpan.');
    redirect($backUrl);
}

/* =====================================================================
   2. HAPUS JADWAL
   ===================================================================== */
if ($action === 'delete') {
    $empId    = (int) input('employee_id', 0);
    $workDate = (string) input('work_date');

    if ($empId <= 0 || !valid_date($workDate)) {
        $msg = 'Parameter hapus jadwal tidak valid.';
        if ($isAjax) json_response(['ok' => false, 'message' => $msg], 422);
        flash('danger', $msg);
        redirect($backUrl);
    }

    if (!$isAdmin) {
        $st = $pdo->prepare('SELECT origin_branch_id FROM employees WHERE id = ?');
        $st->execute([$empId]);
        if ((int) $st->fetchColumn() !== (int) $u['branch_id']) {
            $msg = 'Anda tidak berhak menghapus jadwal karyawan cabang lain.';
            if ($isAjax) json_response(['ok' => false, 'message' => $msg], 403);
            flash('danger', $msg);
            redirect($backUrl);
        }
        if ($isAdminCabang) {
            $stBko = $pdo->prepare('SELECT is_bko FROM schedules WHERE employee_id = ? AND work_date = ?');
            $stBko->execute([$empId, $workDate]);
            if ((int) $stBko->fetchColumn() === 1) {
                $msg = 'Jadwal perbantuan (BKO) hanya dapat dihapus oleh SPV atau Admin DC.';
                if ($isAjax) json_response(['ok' => false, 'message' => $msg], 403);
                flash('danger', $msg);
                redirect($backUrl);
            }
        }
    }

    $pdo->prepare('DELETE FROM schedules WHERE employee_id = ? AND work_date = ?')->execute([$empId, $workDate]);
    write_log('schedule', "DELETE emp={$empId} date={$workDate} by={$u['username']}");

    if ($isAjax) {
        json_response(['ok' => true, 'message' => 'Jadwal berhasil dihapus.']);
    }
    flash('success', 'Jadwal berhasil dihapus.');
    redirect($backUrl);
}

/* =====================================================================
   3. COPY JADWAL MINGGU SEBELUMNYA
   ===================================================================== */
if ($action === 'copy_prev_week') {
    $targetStart = (string) input('week_start');
    $branchId    = $isAdmin ? (int) input('branch', 0) : (int) ($u['branch_id'] ?? 0);

    if (!valid_date($targetStart)) {
        flash('danger', 'Tanggal awal minggu tidak valid.');
        redirect($backUrl);
    }

    $srcStart = date('Y-m-d', strtotime($targetStart . ' -7 days'));
    $srcEnd   = date('Y-m-d', strtotime($targetStart . ' -1 days'));

    $sql = "SELECT s.employee_id, s.work_date, s.shift_name, s.assigned_branch_id, s.is_bko, s.notes
              FROM schedules s
              JOIN employees e ON e.id = s.employee_id
             WHERE s.work_date BETWEEN :start AND :end
               AND e.employment_status <> 'resign'";
    $params = [':start' => $srcStart, ':end' => $srcEnd];
    if ($branchId > 0) {
        $sql .= ' AND e.origin_branch_id = :branch';
        $params[':branch'] = $branchId;
    }
    if (!$isAdmin && $branchId <= 0) {
        flash('danger', 'Akun Anda belum terhubung ke cabang.');
        redirect($backUrl);
    }
    if ($isAdminCabang) {
        // Admin Cabang tidak menyalin jadwal BKO (lintas cabang)
        $sql .= ' AND s.is_bko = 0';
    }

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    if (!$rows) {
        flash('warning', 'Tidak ada jadwal pada minggu sebelumnya (' . tgl_id($srcStart, true) . ' – ' . tgl_id($srcEnd, true) . ') untuk disalin.');
        redirect($backUrl);
    }

    $ins = $pdo->prepare(
        'INSERT INTO schedules (employee_id, work_date, shift_name, assigned_branch_id, is_bko, notes)
         VALUES (?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
           shift_name = VALUES(shift_name),
           assigned_branch_id = VALUES(assigned_branch_id),
           is_bko = VALUES(is_bko),
           notes = VALUES(notes)'
    );

    $copied = 0;
    $pdo->beginTransaction();
    try {
        foreach ($rows as $r) {
            $newDate = date('Y-m-d', strtotime($r['work_date'] . ' +7 days'));
            $ins->execute([
                $r['employee_id'], $newDate, $r['shift_name'],
                $r['assigned_branch_id'], $r['is_bko'], $r['notes'],
            ]);
            $copied++;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        error_log('[schedules.copy] ' . $ex->getMessage());
        flash('danger', 'Gagal menyalin jadwal minggu sebelumnya.');
        redirect($backUrl);
    }

    write_log('schedule', "COPY_WEEK src={$srcStart} target={$targetStart} branch={$branchId} count={$copied} by={$u['username']}");
    flash('success', "Berhasil menyalin {$copied} jadwal dari minggu lalu (" . tgl_id($srcStart, true) . ' – ' . tgl_id($srcEnd, true) . ').');
    redirect($backUrl);
}

flash('warning', 'Aksi tidak dikenal.');
redirect($backUrl);
