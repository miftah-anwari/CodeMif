<?php
declare(strict_types=1);

/**
 * Bootstrap: dipanggil di awal setiap halaman publik.
 * Mengatur path, autoloader, .env, timezone, dan penanganan error.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

require_once BASE_PATH . '/app/Core/Autoloader.php';
\App\Core\Autoloader::register(BASE_PATH . '/app');

\App\Core\Env::load(BASE_PATH . '/.env');

date_default_timezone_set((string) \App\Core\Config::get('app.timezone', 'Asia/Jakarta'));

$debug = (bool) \App\Core\Config::get('app.debug', false);

error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');

set_exception_handler(static function (\Throwable $e) use ($debug): void {
    \App\Core\Logger::error($e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }

    echo '<!doctype html><meta charset="utf-8"><title>Terjadi kesalahan</title>';
    echo '<body style="font-family:sans-serif;background:#0B1020;color:#F8FAFC;padding:40px;line-height:1.6">';
    echo '<h1 style="color:#F87171;margin-bottom:8px">Terjadi kesalahan pada server</h1>';
    echo '<p style="color:#94A3B8;margin-bottom:24px">Silakan periksa konfigurasi server atau log aplikasi.</p>';

    if ($debug) {
        $details = $e->getMessage() . "\nLokasi: " . $e->getFile() . ':' . $e->getLine();
        if ($e->getPrevious() !== null) {
            $details .= "\n\nPenyebab teknis: " . $e->getPrevious()->getMessage();
        }
        echo '<pre style="background:#121A2B;padding:16px;border-radius:8px;color:#F87171;font-family:monospace;white-space:pre-wrap;margin-bottom:20px">'
            . htmlspecialchars($details, ENT_QUOTES, 'UTF-8')
            . '</pre>';

        if (str_contains(strtolower($e->getMessage()), 'database')) {
            echo '<div style="background:#1E293B;padding:16px;border-radius:8px;color:#CBD5E1;font-size:14px;border-left:4px solid #38BDF8">';
            echo '<strong style="color:#38BDF8">Panduan Cepat Masalah Database:</strong><br>';
            echo '1. <strong>Jika menjalankan di Komputer Lokal (Laragon):</strong> Pastikan MySQL aktif, <code>DB_HOST=127.0.0.1</code>, dan <code>DB_NAME=codenexa_db</code> pada file <code>.env</code>.<br>';
            echo '2. <strong>Jika mengonlinekan ke Hosting (InfinityFree/cPanel):</strong> Jangan gunakan <code>127.0.0.1</code>! Masukkan Host MySQL hosting (misal: <code>sql104.infinityfree.com</code>), nama database, username, dan password dari panel hosting pada file <code>.env</code> di hosting.<br>';
            echo '3. <strong>Catatan:</strong> Host database hosting gratis (seperti InfinityFree) <em>tidak bisa</em> diakses langsung dari komputer lokal Anda; host tersebut hanya bekerja saat script berjalan di server hosting.';
            echo '</div>';
        }
    }

    echo '</body>';
});
