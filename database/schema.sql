-- =====================================================================
--  HRIS CV. Mili Rejeki - Skema Database MySQL / MariaDB
--  Versi  : 1.0 (Fase 1, siap untuk Fase 2-4)
--  Engine : InnoDB, utf8mb4
--  Cara pakai: cPanel > phpMyAdmin > pilih database > Import file ini.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `login_attempts`;
DROP TABLE IF EXISTS `announcements`;
DROP TABLE IF EXISTS `warnings`;
DROP TABLE IF EXISTS `payrolls`;
DROP TABLE IF EXISTS `payroll_periods`;
DROP TABLE IF EXISTS `attendances`;
DROP TABLE IF EXISTS `leave_requests`;
DROP TABLE IF EXISTS `schedules`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `employees`;
DROP TABLE IF EXISTS `branches`;

-- ---------------------------------------------------------------------
-- Master Cabang
-- ---------------------------------------------------------------------
CREATE TABLE `branches` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`       VARCHAR(20)  NOT NULL,
  `name`       VARCHAR(100) NOT NULL,
  `address`    VARCHAR(255) NULL,
  `is_active`  TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_branches_code` (`code`),
  KEY `idx_branches_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Master Karyawan
-- ---------------------------------------------------------------------
CREATE TABLE `employees` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nik`               VARCHAR(30)  NOT NULL,
  `pin_mesin`         VARCHAR(20)  NULL COMMENT 'PIN/ID pada mesin fingerprint (import absen Fase 2)',
  `full_name`         VARCHAR(120) NOT NULL,
  `gender`            ENUM('L','P') NULL,
  `email`             VARCHAR(120) NULL,
  `phone`             VARCHAR(25)  NULL,
  `no_ktp`            VARCHAR(20)  NULL,
  `bank_name`         VARCHAR(30)  NULL,
  `bank_account`      VARCHAR(40)  NULL,
  `origin_branch_id`  INT UNSIGNED NULL,
  `position`          VARCHAR(80)  NULL,
  `join_date`         DATE         NULL,
  `birth_date`        DATE         NULL,
  `base_salary`       DECIMAL(14,2) NOT NULL DEFAULT 0,
  `employment_status` ENUM('aktif','resign','magang') NOT NULL DEFAULT 'aktif',
  `contract_end_date` DATE         NULL,
  `resign_date`       DATE         NULL,
  `created_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_employees_nik` (`nik`),
  UNIQUE KEY `uq_employees_pin` (`pin_mesin`),
  KEY `idx_employees_branch` (`origin_branch_id`),
  KEY `idx_employees_status` (`employment_status`),
  KEY `idx_employees_birth` (`birth_date`),
  KEY `idx_employees_contract` (`contract_end_date`),
  CONSTRAINT `fk_employees_branch` FOREIGN KEY (`origin_branch_id`)
    REFERENCES `branches` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Akun Pengguna (RBAC)
-- ---------------------------------------------------------------------
CREATE TABLE `users` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`      VARCHAR(50)  NOT NULL,
  `email`         VARCHAR(120) NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role`          ENUM('admin_dc','spv','admin_cabang','karyawan') NOT NULL DEFAULT 'karyawan',
  `employee_id`   INT UNSIGNED NULL,
  `branch_id`     INT UNSIGNED NULL COMMENT 'Cabang yang dinaungi (khusus SPV)',
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `last_login_at` DATETIME     NULL,
  `created_at`    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  KEY `idx_users_role` (`role`),
  KEY `idx_users_employee` (`employee_id`),
  KEY `idx_users_branch` (`branch_id`),
  CONSTRAINT `fk_users_employee` FOREIGN KEY (`employee_id`)
    REFERENCES `employees` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_users_branch` FOREIGN KEY (`branch_id`)
    REFERENCES `branches` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Jadwal Kerja & Perbantuan (BKO)
-- ---------------------------------------------------------------------
CREATE TABLE `schedules` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id`        INT UNSIGNED NOT NULL,
  `work_date`          DATE         NOT NULL,
  `shift_name`         VARCHAR(50)  NOT NULL,
  `assigned_branch_id` INT UNSIGNED NULL COMMENT 'Bisa berbeda dari origin_branch_id (BKO)',
  `is_bko`             TINYINT(1)   NOT NULL DEFAULT 0,
  `notes`              VARCHAR(255) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_schedules_emp_date` (`employee_id`, `work_date`),
  KEY `idx_schedules_date` (`work_date`),
  KEY `idx_schedules_branch` (`assigned_branch_id`),
  KEY `idx_schedules_bko` (`is_bko`),
  CONSTRAINT `fk_schedules_employee` FOREIGN KEY (`employee_id`)
    REFERENCES `employees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_schedules_branch` FOREIGN KEY (`assigned_branch_id`)
    REFERENCES `branches` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Pengajuan Izin / Sakit / Cuti
-- ---------------------------------------------------------------------
CREATE TABLE `leave_requests` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id`     INT UNSIGNED NOT NULL,
  `type`            ENUM('izin','sakit','cuti') NOT NULL,
  `start_date`      DATE         NOT NULL,
  `end_date`        DATE         NOT NULL,
  `reason`          TEXT         NULL,
  `attachment_path` VARCHAR(255) NULL,
  `status`          ENUM('menunggu','disetujui','ditolak') NOT NULL DEFAULT 'menunggu',
  `approved_by`     INT UNSIGNED NULL,
  `approval_note`   VARCHAR(255) NULL,
  `created_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_leave_employee` (`employee_id`),
  KEY `idx_leave_status` (`status`),
  KEY `idx_leave_dates` (`start_date`, `end_date`),
  CONSTRAINT `fk_leave_employee` FOREIGN KEY (`employee_id`)
    REFERENCES `employees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_leave_approver` FOREIGN KEY (`approved_by`)
    REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Rekap Absensi (hasil import mesin - Fase 2)
-- ---------------------------------------------------------------------
CREATE TABLE `attendances` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id`         INT UNSIGNED NOT NULL,
  `work_date`           DATE         NOT NULL,
  `clock_in`            TIME         NULL,
  `clock_out`           TIME         NULL,
  `late_minutes`        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `early_leave_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `status`              ENUM('hadir','terlambat','tidak_lengkap','izin','sakit','cuti','alpa','libur') NOT NULL DEFAULT 'hadir',
  `source_file`         VARCHAR(255) NULL,
  `notes`               VARCHAR(255) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attendance_emp_date` (`employee_id`, `work_date`),
  KEY `idx_attendance_date` (`work_date`),
  KEY `idx_attendance_status` (`status`),
  CONSTRAINT `fk_attendance_employee` FOREIGN KEY (`employee_id`)
    REFERENCES `employees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Periode Penggajian (Fase 3)
-- ---------------------------------------------------------------------
CREATE TABLE `payroll_periods` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `period_month` TINYINT UNSIGNED NOT NULL,
  `period_year`  SMALLINT UNSIGNED NOT NULL,
  `status`       ENUM('draft','locked','sending','sent') NOT NULL DEFAULT 'draft',
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_period` (`period_year`, `period_month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Slip Gaji (Fase 3 & 4)
-- ---------------------------------------------------------------------
CREATE TABLE `payrolls` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `period_id`      INT UNSIGNED NOT NULL,
  `employee_id`    INT UNSIGNED NOT NULL,
  `base_salary`    DECIMAL(14,2) NOT NULL DEFAULT 0,
  `allowance`      DECIMAL(14,2) NOT NULL DEFAULT 0,
  `overtime`       DECIMAL(14,2) NOT NULL DEFAULT 0,
  `bko_incentive`  DECIMAL(14,2) NOT NULL DEFAULT 0,
  `deduction_late` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `deduction_loan` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `deduction_bpjs` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `net_salary`     DECIMAL(14,2) NOT NULL DEFAULT 0,
  `detail_json`    TEXT          NULL,
  `pdf_path`       VARCHAR(255)  NULL,
  `email_status`   ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
  `sent_at`        DATETIME      NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payroll_period_emp` (`period_id`, `employee_id`),
  KEY `idx_payroll_employee` (`employee_id`),
  KEY `idx_payroll_email` (`email_status`),
  CONSTRAINT `fk_payroll_period` FOREIGN KEY (`period_id`)
    REFERENCES `payroll_periods` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_payroll_employee` FOREIGN KEY (`employee_id`)
    REFERENCES `employees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Surat Peringatan (SP)
-- ---------------------------------------------------------------------
CREATE TABLE `warnings` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `employee_id` INT UNSIGNED NOT NULL,
  `level`       ENUM('SP-1','SP-2','SP-3') NOT NULL,
  `start_date`  DATE NOT NULL,
  `end_date`    DATE NOT NULL,
  `description` TEXT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_warnings_employee` (`employee_id`),
  KEY `idx_warnings_end` (`end_date`),
  CONSTRAINT `fk_warnings_employee` FOREIGN KEY (`employee_id`)
    REFERENCES `employees` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Pengumuman
-- ---------------------------------------------------------------------
CREATE TABLE `announcements` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`      VARCHAR(150) NOT NULL,
  `content`    TEXT NOT NULL,
  `created_by` INT UNSIGNED NULL,
  `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_announcements_active` (`is_active`),
  CONSTRAINT `fk_announcements_user` FOREIGN KEY (`created_by`)
    REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Pembatasan percobaan login (anti brute-force)
-- ---------------------------------------------------------------------
CREATE TABLE `login_attempts` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip_address`   VARCHAR(45) NOT NULL,
  `username`     VARCHAR(50) NULL,
  `attempted_at` DATETIME    NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_login_ip_time` (`ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
--  DATA AWAL
-- =====================================================================

INSERT INTO `branches` (`code`, `name`, `address`, `is_active`) VALUES
('MR01', 'Mili Rejeki 1',  NULL, 1),
('MR02', 'Mili Rejeki 2',  NULL, 1),
('MR03', 'Mili Rejeki 3',  NULL, 1),
('MR04', 'Mili Rejeki 4',  NULL, 1),
('MR05', 'Mili Rejeki 5',  NULL, 1),
('MR06', 'Mili Rejeki 6',  NULL, 1),
('MR07', 'Mili Rejeki 7',  NULL, 1),
('MR08', 'Mili Rejeki 8',  NULL, 1),
('MR09', 'Mili Rejeki 9',  NULL, 1),
('MR10', 'Mili Rejeki 10', NULL, 1),
('MR11', 'Mili Rejeki 11', NULL, 1),
('MR12', 'Mili Rejeki 12', NULL, 1),
('MR13', 'Mili Rejeki 13', NULL, 1),
('MR14', 'Mili Rejeki 14', NULL, 1),
('MR15', 'Mili Rejeki 15', NULL, 1),
('MR16', 'Mili Rejeki 16', NULL, 1),
('MRP',  'Mili Rejeki Point',   NULL, 1),
('MRG',  'Mili Rejeki Grosir',  NULL, 1),
('MRC',  'Mili Rejeki Corner',  NULL, 1),
('DC',   'Distribution Center', NULL, 1),
('OJJ',  'Outlet Jajan Jowo',   NULL, 1);

-- Akun default Admin DC
--   username : admin
--   password : password123   (bcrypt / password_hash PASSWORD_DEFAULT)
--   >>> SEGERA GANTI PASSWORD SETELAH LOGIN PERTAMA <<<
INSERT INTO `users` (`username`, `email`, `password_hash`, `role`, `employee_id`, `branch_id`, `is_active`) VALUES
('admin', 'admin@milirejeki.com', '$2y$10$O8CTOaVqY7BuG75jFnCvkuU8k91weJLifskobDoIR8aCJd8avHohu', 'admin_dc', NULL, NULL, 1);

INSERT INTO `announcements` (`title`, `content`, `created_by`, `is_active`) VALUES
('Selamat datang di HRIS Mili Rejeki', 'Sistem HRIS internal CV. Mili Rejeki kini aktif. Jadwal, pengajuan izin, dan slip gaji akan tersedia bertahap.', 1, 1);
