<?php
/**
 * Koneksi PDO MySQL (singleton ringan).
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

final class Database
{
    private static ?PDO $pdo = null;

    public static function connection(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
            );
            try {
                self::$pdo = new PDO($dsn, DB_USER, DB_PASS, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_PERSISTENT         => false,
                ]);
                self::$pdo->exec("SET time_zone = '+07:00'");
            } catch (PDOException $e) {
                error_log('[DB] ' . $e->getMessage());
                http_response_code(500);
                $msg = DEV_MODE
                    ? 'Koneksi database gagal: ' . htmlspecialchars($e->getMessage())
                    : 'Layanan sedang tidak tersedia. Silakan coba beberapa saat lagi.';
                exit('<div style="font-family:system-ui;padding:40px;color:#b3261e">' . $msg . '</div>');
            }
        }
        return self::$pdo;
    }

    /** Uji koneksi tanpa menghentikan eksekusi (dipakai di System Health). */
    public static function test(): array
    {
        try {
            $pdo = self::connection();
            $ver = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            return ['ok' => true, 'version' => $ver];
        } catch (Throwable $e) {
            return ['ok' => false, 'version' => $e->getMessage()];
        }
    }

    private function __construct() {}
}

/** Helper singkat: db()->prepare(...) */
function db(): PDO
{
    return Database::connection();
}
