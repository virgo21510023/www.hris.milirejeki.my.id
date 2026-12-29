-- Migrasi: tambah kolom detail_json pada tabel payrolls untuk menyimpan rincian komponen slip gaji
-- (Otomatis dijalankan juga oleh PayrollHelper::ensureSchema() saat halaman Payroll dibuka.)
ALTER TABLE `payrolls`
  ADD COLUMN `detail_json` TEXT NULL AFTER `net_salary`;
