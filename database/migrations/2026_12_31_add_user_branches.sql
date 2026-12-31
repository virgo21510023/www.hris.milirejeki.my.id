-- Migrasi multi-cabang untuk role SPV (Supervisor memegang beberapa outlet)
CREATE TABLE IF NOT EXISTS user_branches (
    user_id INT NOT NULL,
    branch_id INT NOT NULL,
    PRIMARY KEY (user_id, branch_id),
    KEY idx_ub_branch (branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Salin cabang tunggal yang sudah ada untuk user SPV ke tabel pivot
INSERT IGNORE INTO user_branches (user_id, branch_id)
SELECT id, branch_id FROM users WHERE role = 'spv' AND branch_id IS NOT NULL;
