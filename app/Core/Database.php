<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Koneksi database terpusat (singleton).
 * Semua kelas lain cukup memanggil Database::connection().
 */
final class Database
{
    private static ?PDO $pdo = null;

    private function __construct()
    {
    }

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $cfg = Config::get('database');

        $host     = !empty($cfg['host']) ? (string)$cfg['host'] : (string)Env::get('DB_HOST', '127.0.0.1');
        $port     = !empty($cfg['port']) ? (int)$cfg['port'] : (int)Env::get('DB_PORT', 3306);
        $database = !empty($cfg['database']) ? (string)$cfg['database'] : (string)Env::get('DB_NAME', 'codenexa_db');
        $username = !empty($cfg['username']) ? (string)$cfg['username'] : (string)Env::get('DB_USER', 'root');
        $password = isset($cfg['password']) && $cfg['password'] !== '' ? (string)$cfg['password'] : (string)Env::get('DB_PASS', '');
        $charset  = !empty($cfg['charset']) ? (string)$cfg['charset'] : (string)Env::get('DB_CHARSET', 'utf8mb4');
        $tzConfig = !empty($cfg['timezone']) ? (string)$cfg['timezone'] : (string)Env::get('DB_TIMEZONE', '+07:00');

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $database,
            $charset
        );

        try {
            $pdo = new PDO($dsn, $username, $password, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ]);

            $tz = preg_match('/^[+-]\d{2}:\d{2}$/', $tzConfig) ? $tzConfig : '+00:00';
            @$pdo->exec("SET time_zone = '" . $tz . "'");
        } catch (PDOException $e) {
            Logger::error('Koneksi database gagal', [
                'code'     => $e->getCode(),
                'message'  => $e->getMessage(),
                'host'     => $host,
                'port'     => $port,
                'database' => $database,
                'username' => $username,
            ]);

            $debug = (bool) Config::get('app.debug', false);
            $msg = 'Tidak dapat terhubung ke database.';
            if ($debug) {
                $msg .= ' Detail: ' . $e->getMessage() . ' [Host: ' . $host . ', Database: ' . $database . ', User: ' . $username . ']';
            }

            throw new RuntimeException($msg, 500, $e);
        }

        return self::$pdo = $pdo;
    }

    /** Cek cepat apakah koneksi berhasil. */
    public static function ping(): bool
    {
        try {
            return (int) self::connection()->query('SELECT 1')->fetchColumn() === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Jalankan fungsi di dalam transaksi; rollback otomatis jika terjadi error. */
    public static function transaction(callable $callback)
    {
        $pdo = self::connection();
        $pdo->beginTransaction();

        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
