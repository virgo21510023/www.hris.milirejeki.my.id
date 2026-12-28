-- Migrasi: tambah role 'admin_cabang' (Admin Cabang / Admin Toko)
-- Jalankan sekali di phpMyAdmin pada database produksi.
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('admin_dc','spv','admin_cabang','karyawan') NOT NULL DEFAULT 'karyawan';
