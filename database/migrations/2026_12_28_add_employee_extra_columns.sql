-- Migrasi: tambah kolom data pribadi, rekening bank, dan tanggal resign pada tabel employees
-- Jalankan sekali di phpMyAdmin pada database produksi.
ALTER TABLE `employees`
  ADD COLUMN `gender` ENUM('L','P') NULL AFTER `full_name`,
  ADD COLUMN `no_ktp` VARCHAR(20) NULL AFTER `phone`,
  ADD COLUMN `bank_name` VARCHAR(30) NULL AFTER `no_ktp`,
  ADD COLUMN `bank_account` VARCHAR(40) NULL AFTER `bank_name`,
  ADD COLUMN `resign_date` DATE NULL AFTER `contract_end_date`;
