<?php
/**
 * DevTools - utilitas Developer Options (seed, clean, backup, health).
 * Hanya dimuat oleh modules/developer/developer.php (admin_dc + DEV_MODE).
 */

declare(strict_types=1);

if (!defined('HRIS_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class DevTools
{
    /** Cabang default (sama dengan schema.sql). */
    public const DEFAULT_BRANCHES = [
        ['MR01', 'Mili Rejeki 1'], ['MR02', 'Mili Rejeki 2'], ['MR03', 'Mili Rejeki 3'], ['MR04', 'Mili Rejeki 4'],
        ['MR05', 'Mili Rejeki 5'], ['MR06', 'Mili Rejeki 6'], ['MR07', 'Mili Rejeki 7'], ['MR08', 'Mili Rejeki 8'],
        ['MR09', 'Mili Rejeki 9'], ['MR10', 'Mili Rejeki 10'], ['MR11', 'Mili Rejeki 11'], ['MR12', 'Mili Rejeki 12'],
        ['MR13', 'Mili Rejeki 13'], ['MR14', 'Mili Rejeki 14'], ['MR15', 'Mili Rejeki 15'], ['MR16', 'Mili Rejeki 16'],
        ['MRP', 'Mili Rejeki Point'], ['MRG', 'Mili Rejeki Grosir'], ['MRC', 'Mili Rejeki Corner'],
        ['DC', 'Distribution Center'], ['OJJ', 'Outlet Jajan Jowo'],
    ];

    /** Tabel transaksi & karyawan yang dikosongkan saat Clean Database. */
    public const CLEAN_TABLES = [
        'schedules', 'leave_requests', 'attendances', 'payrolls', 'payroll_periods',
        'warnings', 'announcements', 'login_attempts', 'employees',
    ];

    private const PROTECTED_FILES = ['.htaccess', 'index.html', 'index.php', '.gitkeep', 'web.config'];

    /* =================================================================
       SEED DUMMY DATA
       ================================================================= */
    public static function seed(PDO $pdo, string $mode, int $adminId, bool $withAttendances = false): array
    {
        $full    = $mode === 'full';
        $nBranch = $full ? 5 : 3;
        $nEmp    = $full ? 30 : 10;

        $dummyBranches = [
            ['DMY-01', 'Mili Rejeki Dummy Pusat', 'Jl. Merdeka No. 1 (data dummy)'],
            ['DMY-02', 'Mili Rejeki Dummy Timur', 'Jl. Diponegoro No. 22 (data dummy)'],
            ['DMY-03', 'Mili Rejeki Dummy Barat', 'Jl. Sudirman No. 8 (data dummy)'],
            ['DMY-04', 'Mili Rejeki Dummy Grosir', 'Jl. Pasar Baru No. 17 (data dummy)'],
            ['DMY-05', 'Mili Rejeki Dummy Corner', 'Jl. Pemuda No. 5 (data dummy)'],
        ];
        $firstNames = ['Agus', 'Budi', 'Citra', 'Dewi', 'Eko', 'Fitri', 'Gilang', 'Hana', 'Indra', 'Joko', 'Kartika', 'Lestari',
            'Made', 'Nur', 'Oki', 'Putri', 'Rina', 'Sari', 'Teguh', 'Umi', 'Wahyu', 'Yuni', 'Rizky', 'Ayu', 'Bayu', 'Siti', 'Dimas', 'Anisa'];
        $lastNames = ['Santoso', 'Wijaya', 'Lestari', 'Pratama', 'Saputra', 'Rahmawati', 'Hidayat', 'Kusuma', 'Nugroho',
            'Permata', 'Setiawan', 'Utami', 'Susanto', 'Wulandari', 'Firmansyah', 'Handayani'];
        $positions = [
            ['Kepala Toko', 4200000], ['Kasir', 2900000], ['Pramuniaga', 2700000], ['Staff Gudang', 2800000],
            ['Driver', 3000000], ['Admin', 3100000], ['Helper', 2500000],
        ];

        $pdo->beginTransaction();
        try {
            // 1. Cabang dummy (upsert berdasarkan kode)
            $stB = $pdo->prepare('INSERT INTO branches (code, name, address, is_active) VALUES (?, ?, ?, 1)
                                  ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id), is_active = 1');
            $branchIds = [];
            foreach (array_slice($dummyBranches, 0, $nBranch) as [$code, $name, $addr]) {
                $stB->execute([$code, $name, $addr]);
                $branchIds[] = (int) $pdo->lastInsertId();
            }

            // 2. Karyawan
            $pin = (int) $pdo->query('SELECT COALESCE(MAX(CAST(pin_mesin AS UNSIGNED)), 1000) FROM employees')->fetchColumn();
            $stE = $pdo->prepare('INSERT INTO employees (nik, pin_mesin, full_name, email, phone, origin_branch_id, position, join_date,
                                  birth_date, base_salary, employment_status, contract_end_date) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $stamp = date('ymdHis');
            $employees = [];
            $thisMonth = (int) date('n');
            for ($i = 0; $i < $nEmp; $i++) {
                $name = $firstNames[array_rand($firstNames)] . ' ' . $lastNames[array_rand($lastNames)];
                [$pos, $sal] = $i === 0 ? ['Supervisor', 4500000] : $positions[array_rand($positions)];
                $branchId = $branchIds[$i % count($branchIds)];

                $roll = random_int(1, 100);
                $status = $i < 2 ? 'aktif' : ($roll <= 70 ? 'aktif' : ($roll <= 90 ? 'magang' : 'resign'));

                // ~30% ulang tahun bulan ini (agar pengingat dashboard terlihat)
                $year  = random_int(1975, 2005);
                $month = ($i % 3 === 0) ? $thisMonth : random_int(1, 12);
                $day   = random_int(1, (int) date('t', mktime(0, 0, 0, $month, 1, $year)));
                $birth = sprintf('%04d-%02d-%02d', $year, $month, $day);

                $join = date('Y-m-d', strtotime('-' . random_int(30, 1800) . ' days'));

                $contract = null;
                if ($status === 'magang') {
                    $contract = date('Y-m-d', strtotime('+' . random_int(3, 90) . ' days'));
                } elseif ($status === 'aktif' && ($i % 4 === 1)) {
                    $contract = date('Y-m-d', strtotime('+' . random_int(1, 30) . ' days')); // pasti muncul di pengingat
                } elseif ($status === 'aktif' && random_int(1, 100) <= 30) {
                    $contract = date('Y-m-d', strtotime('+' . random_int(31, 365) . ' days'));
                }

                $nik   = 'DMY' . $stamp . sprintf('%02d', $i + 1);
                $slug  = strtolower(str_replace(' ', '.', $name));
                $email = $slug . ($i + 1) . '@dummy.milirejeki.test';
                $phone = '08' . random_int(11, 99) . random_int(1000000, 9999999);
                $salary = $sal + random_int(0, 10) * 50000;

                $stE->execute([$nik, (string) (++$pin), $name, $email, $phone, $branchId, $pos, $join, $birth, $salary, $status, $contract]);
                $employees[] = ['id' => (int) $pdo->lastInsertId(), 'branch' => $branchId, 'status' => $status, 'name' => $name];
            }

            // 3. Akun demo SPV & Karyawan (password: password123)
            $hash = password_hash('password123', PASSWORD_DEFAULT);
            $stU = $pdo->prepare("INSERT INTO users (username, email, password_hash, role, employee_id, branch_id, is_active)
                                  VALUES (?, ?, ?, ?, ?, ?, 1)
                                  ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role),
                                  employee_id = VALUES(employee_id), branch_id = VALUES(branch_id), is_active = 1");
            $stU->execute(['spv_demo', null, $hash, 'spv', $employees[0]['id'], $employees[0]['branch'], ]);
            $stU->execute(['karyawan_demo', null, $hash, 'karyawan', $employees[1]['id'], null]);

            $result = ['branches' => count($branchIds), 'employees' => count($employees), 'warnings' => 0, 'schedules' => 0, 'attendances' => 0];

            if ($full) {
                // 4. Contoh Surat Peringatan
                $stW = $pdo->prepare('INSERT INTO warnings (employee_id, level, start_date, end_date, description) VALUES (?,?,?,?,?)');
                $spSamples = [
                    ['SP-1', 'Terlambat masuk kerja lebih dari 5 kali dalam satu bulan.'],
                    ['SP-2', 'Tidak masuk tanpa keterangan (alpa) 2 hari berturut-turut.'],
                    ['SP-1', 'Selisih kas saat closing shift.'],
                    ['SP-3', 'Pelanggaran SOP berulang setelah SP-2.'],
                ];
                $actives = array_values(array_filter($employees, static fn($e) => $e['status'] !== 'resign'));
                foreach ($spSamples as $k => [$level, $desc]) {
                    $emp = $actives[($k * 5 + 3) % count($actives)];
                    $start = date('Y-m-d', strtotime('-' . random_int(0, 60) . ' days'));
                    $stW->execute([$emp['id'], $level, $start, date('Y-m-d', strtotime($start . ' +6 months')), $desc]);
                    $result['warnings']++;
                }

                // 5. Jadwal 7 hari ke depan + Perbantuan (BKO)
                $shifts = ['Pagi (07:00-15:00)', 'Siang (14:00-22:00)', 'Middle (10:00-18:00)'];
                $stS = $pdo->prepare('INSERT IGNORE INTO schedules (employee_id, work_date, shift_name, assigned_branch_id, is_bko, notes) VALUES (?,?,?,?,?,?)');
                foreach ($actives as $idx => $emp) {
                    for ($d = 0; $d < 7; $d++) {
                        $date = date('Y-m-d', strtotime("+{$d} days"));
                        if (($idx + $d) % 7 === 6) {
                            $stS->execute([$emp['id'], $date, 'Libur', $emp['branch'], 0, null]);
                        } else {
                            $isBko = count($branchIds) > 1 && random_int(1, 100) <= 15;
                            $target = $emp['branch'];
                            if ($isBko) {
                                $others = array_values(array_diff($branchIds, [$emp['branch']]));
                                $target = $others[array_rand($others)];
                            }
                            $stS->execute([$emp['id'], $date, $shifts[($idx + $d) % 3], $target, $isBko ? 1 : 0, $isBko ? 'Perbantuan (BKO) - data dummy' : null]);
                        }
                        $result['schedules'] += $stS->rowCount();
                    }
                }

                // 6. Pengumuman contoh
                $pdo->prepare('INSERT INTO announcements (title, content, created_by, is_active) VALUES (?,?,?,1)')
                    ->execute(['[Dummy] Stock opname akhir bulan', 'Seluruh cabang melaksanakan stock opname pada tanggal 30. Jadwal shift menyesuaikan.', $adminId]);
            }

            // 7. Dummy Absensi 1 bulan terakhir (opsional)
            if ($withAttendances) {
                $actives = array_values(array_filter($employees, static fn($e) => $e['status'] !== 'resign'));
                $stAtt = $pdo->prepare(
                    'INSERT IGNORE INTO attendances (employee_id, work_date, clock_in, clock_out, late_minutes, early_leave_minutes, status, source_file)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                for ($d = 30; $d >= 1; $d--) {
                    $dt = date('Y-m-d', strtotime("-{$d} days"));
                    if ((int) date('w', strtotime($dt)) === 0) continue; // Minggu libur
                    foreach ($actives as $emp) {
                        $roll = random_int(1, 100);
                        if ($roll <= 75) {
                            $min = random_int(0, 5);
                            $stAtt->execute([$emp['id'], $dt, sprintf('08:%02d:00', $min), sprintf('16:%02d:00', random_int(0, 15)), $min, 0, 'hadir', 'seed_dummy.csv']);
                        } elseif ($roll <= 92) {
                            $late = random_int(6, 45);
                            $stAtt->execute([$emp['id'], $dt, sprintf('08:%02d:00', $late), '16:05:00', $late, 0, 'terlambat', 'seed_dummy.csv']);
                        } else {
                            $stAtt->execute([$emp['id'], $dt, '08:02:00', null, 2, 0, 'tidak_lengkap', 'seed_dummy.csv']);
                        }
                        $result['attendances'] += $stAtt->rowCount();
                    }
                }
            }

            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /* =================================================================
       CLEAN DATABASE (akun Admin DC tetap aman)
       ================================================================= */
    public static function clean(PDO $pdo, bool $resetBranches): array
    {
        $done = [];
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $pdo->exec("UPDATE users SET employee_id = NULL, branch_id = NULL WHERE role = 'admin_dc'");
            $deletedUsers = $pdo->exec("DELETE FROM users WHERE role <> 'admin_dc'");
            $done[] = "users (non-admin: {$deletedUsers})";

            foreach (self::CLEAN_TABLES as $t) {
                $pdo->exec("TRUNCATE TABLE `{$t}`");
                $done[] = $t;
            }

            if ($resetBranches) {
                $pdo->exec('TRUNCATE TABLE `branches`');
                $st = $pdo->prepare('INSERT INTO branches (code, name, is_active) VALUES (?, ?, 1)');
                foreach (self::DEFAULT_BRANCHES as [$code, $name]) {
                    $st->execute([$code, $name]);
                }
                $done[] = 'branches (reset ke ' . count(self::DEFAULT_BRANCHES) . ' cabang default)';
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        // Bukti izin ikut dibersihkan karena leave_requests dikosongkan
        $files = self::clearDirectory(UPLOAD_PATH . '/izin');
        $done[] = "uploads/izin ({$files} file)";
        return $done;
    }

    /* =================================================================
       FILE UTILITIES
       ================================================================= */
    public static function clearDirectory(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            if (in_array($f->getFilename(), self::PROTECTED_FILES, true)) {
                continue;
            }
            if ($f->isDir()) {
                @rmdir($f->getPathname());
            } elseif (@unlink($f->getPathname())) {
                $count++;
            }
        }
        return $count;
    }

    public static function dirSize(string $dir): array
    {
        $size = 0;
        $files = 0;
        if (!is_dir($dir)) {
            return ['bytes' => 0, 'files' => 0];
        }
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $size += $f->getSize();
                    $files++;
                }
            }
        } catch (Throwable) {
            // folder tanpa izin baca dilewati
        }
        return ['bytes' => $size, 'files' => $files];
    }

    public static function listFiles(string $dir): array
    {
        $out = [];
        foreach (glob(rtrim($dir, '/') . '/*') ?: [] as $f) {
            if (is_file($f) && !in_array(basename($f), self::PROTECTED_FILES, true)) {
                $out[] = ['name' => basename($f), 'size' => filesize($f), 'mtime' => filemtime($f)];
            }
        }
        usort($out, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        return $out;
    }

    /* =================================================================
       SYSTEM HEALTH
       ================================================================= */
    public static function health(PDO $pdo): array
    {
        $db = Database::test();

        $ext = [];
        foreach (['pdo_mysql' => true, 'gd' => true, 'mbstring' => true, 'openssl' => true,
                  'fileinfo' => false, 'zip' => false, 'curl' => false, 'intl' => false] as $name => $required) {
            $ext[] = ['name' => $name, 'loaded' => extension_loaded($name), 'required' => $required];
        }

        $dirs = [];
        foreach (['uploads' => UPLOAD_PATH, 'uploads/izin' => UPLOAD_PATH . '/izin', 'logs' => LOG_PATH, 'temp' => TEMP_PATH] as $label => $path) {
            $dirs[] = ['name' => $label, 'exists' => is_dir($path), 'writable' => is_dir($path) && is_writable($path)];
        }

        $dbSize = 0;
        $tables = [];
        try {
            $dbSize = (int) $pdo->query('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.TABLES WHERE table_schema = DATABASE()')->fetchColumn();
            foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as $row) {
                $t = $row[0];
                $tables[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '', $t) . '`')->fetchColumn();
            }
        } catch (Throwable) {
        }

        return [
            'php_version' => PHP_VERSION,
            'php_ok'      => version_compare(PHP_VERSION, '8.1.0', '>='),
            'db'          => $db,
            'extensions'  => $ext,
            'dirs'        => $dirs,
            'db_size'     => $dbSize,
            'tables'      => $tables,
            'storage'     => [
                'project' => self::dirSize(ROOT_PATH),
                'uploads' => self::dirSize(UPLOAD_PATH),
                'logs'    => self::dirSize(LOG_PATH),
                'temp'    => self::dirSize(TEMP_PATH),
            ],
            'server' => [
                'Server'              => $_SERVER['SERVER_SOFTWARE'] ?? PHP_SAPI,
                'SAPI'                => PHP_SAPI,
                'memory_limit'        => ini_get('memory_limit'),
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'post_max_size'       => ini_get('post_max_size'),
                'max_execution_time'  => ini_get('max_execution_time') . ' s',
                'Timezone'            => date_default_timezone_get() . ' (' . date('H:i') . ')',
                'OPcache'             => function_exists('opcache_get_status') && @opcache_get_status(false) ? 'Aktif' : 'Tidak aktif',
            ],
        ];
    }

    /* =================================================================
       BACKUP DATABASE (.sql) - streaming langsung ke browser
       ================================================================= */
    public static function streamBackup(PDO $pdo): never
    {
        @set_time_limit(300);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $filename = 'backup_' . preg_replace('/[^a-z0-9_]/i', '_', DB_NAME) . '_' . date('Ymd_His') . '.sql';
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');

        $ver = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        echo "-- =============================================================\n";
        echo "-- Backup Database HRIS " . APP_COMPANY . "\n";
        echo "-- Database : " . DB_NAME . "\n";
        echo "-- Server   : MySQL {$ver}\n";
        echo "-- Dibuat   : " . date('Y-m-d H:i:s') . " (" . APP_TIMEZONE . ")\n";
        echo "-- =============================================================\n\n";
        echo "SET NAMES utf8mb4;\nSET time_zone = '+07:00';\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n";

        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $row) {
            $table = str_replace('`', '', $row[0]);
            $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM);
            echo "-- -------------------------------------------------------------\n";
            echo "-- Tabel `{$table}`\n";
            echo "-- -------------------------------------------------------------\n";
            echo "DROP TABLE IF EXISTS `{$table}`;\n";
            echo $create[1] . ";\n\n";

            $offset = 0;
            $chunk = 500;
            do {
                $rows = $pdo->query("SELECT * FROM `{$table}` LIMIT {$chunk} OFFSET {$offset}")->fetchAll(PDO::FETCH_ASSOC);
                if ($rows) {
                    $cols = '`' . implode('`, `', array_keys($rows[0])) . '`';
                    foreach (array_chunk($rows, 100) as $batch) {
                        $values = [];
                        foreach ($batch as $r) {
                            $vals = array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($r));
                            $values[] = '(' . implode(', ', $vals) . ')';
                        }
                        echo "INSERT INTO `{$table}` ({$cols}) VALUES\n" . implode(",\n", $values) . ";\n";
                    }
                    flush();
                }
                $offset += $chunk;
            } while (count($rows) === $chunk);
            echo "\n";
        }
        echo "SET FOREIGN_KEY_CHECKS = 1;\n-- Selesai.\n";
        exit;
    }
}
