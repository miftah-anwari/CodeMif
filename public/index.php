<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Database;
use App\Services\CourseTutor;
use App\Services\CourseTutorException;
use App\Services\WhatsAppPaymentNotifier;

$configUrl = rtrim((string) \App\Core\Config::get('app.url', ''), '/');
$configHost = strtolower((string)parse_url($configUrl, PHP_URL_HOST));
$requestHost = strtolower((string)parse_url('http://' . (string)($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('CodeMif_session');

    $httpsConfigured = strtolower((string)parse_url($configUrl, PHP_URL_SCHEME)) === 'https'
        && $configHost !== ''
        && $requestHost === $configHost;
    $isHttps = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off'
        || isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443
        || $httpsConfigured;

    if (!session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ])) {
        throw new RuntimeException('Unable to configure secure session cookie settings.');
    }

    session_start();
}

$pdo = Database::connection();

// Penentuan Base URL secara fleksibel dan aman (mendukung Localhost, cPanel, maupun InfinityFree).
$configUrl = rtrim((string) \App\Core\Config::get('app.url', ''), '/');
$currentHost = $_SERVER['HTTP_HOST'] ?? '';
$isLocalConfig = $configUrl !== '' && (str_contains($configUrl, 'localhost') || str_contains($configUrl, '127.0.0.1'));
$isOnlineRequest = $currentHost !== '' && !in_array(strtolower(explode(':', $currentHost)[0]), ['localhost', '127.0.0.1', '::1'], true);

if ($configUrl !== '' && !($isLocalConfig && $isOnlineRequest)) {
    $baseUrl = $configUrl;
} else {
    if ($currentHost !== '') {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
        $scheme = $isHttps ? 'https' : 'http';

        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $scriptDir = ($scriptDir === '/' || $scriptDir === '.') ? '' : rtrim($scriptDir, '/');

        $baseUrl = $scheme . '://' . $currentHost . $scriptDir;
    } else {
        $baseUrl = $configUrl !== '' ? $configUrl : '/CodeMif/public';
    }
}
$baseUrl = rtrim($baseUrl, '/');

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function url(string $page = 'dashboard', array $params = []): string {
    global $baseUrl;
    return $baseUrl . '/?page=' . urlencode($page) . ($params ? '&' . http_build_query($params) : '');
}
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
function verify_csrf(): void {
    $sent = $_POST['csrf_token'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        exit('Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.');
    }
}
const LOGIN_MAX_ATTEMPTS = 3;
const LOGIN_LOCK_SECONDS = 600;

function login_attempt_key(string $identity): string {
    return hash('sha256', mb_strtolower(trim($identity), 'UTF-8'));
}
function ensure_login_lockouts_table(PDO $pdo): void {
    static $ready = false;
    if ($ready) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_lockouts (
        identity_key CHAR(64) NOT NULL PRIMARY KEY,
        fail_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
        locked_until BIGINT UNSIGNED NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready = true;
}
/** Sisa detik penguncian (0 = tidak terkunci). */
function login_lock_remaining(PDO $pdo, string $key): int {
    ensure_login_lockouts_table($pdo);
    $stmt = $pdo->prepare('SELECT locked_until FROM login_lockouts WHERE identity_key = ?');
    $stmt->execute([$key]);
    $lockedUntil = $stmt->fetchColumn();
    if ($lockedUntil === false || $lockedUntil === null) return 0;
    return max(0, (int)$lockedUntil - time());
}
/** Mencatat satu kegagalan login. Mengembalikan sisa detik penguncian (0 jika belum terkunci). */
function login_register_failure(PDO $pdo, string $key): int {
    ensure_login_lockouts_table($pdo);
    $now = time();
    $stmt = $pdo->prepare('SELECT fail_count, locked_until FROM login_lockouts WHERE identity_key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if ($row && $row['locked_until'] !== null && (int)$row['locked_until'] > $now) {
        return (int)$row['locked_until'] - $now;
    }
    $fails = (int)($row['fail_count'] ?? 0) + 1;
    $lockedUntil = null;
    if ($fails >= LOGIN_MAX_ATTEMPTS) {
        $lockedUntil = $now + LOGIN_LOCK_SECONDS;
        $fails = 0;
    }
    $upsert = $pdo->prepare('INSERT INTO login_lockouts (identity_key, fail_count, locked_until) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE fail_count = VALUES(fail_count), locked_until = VALUES(locked_until)');
    $upsert->execute([$key, $fails, $lockedUntil]);
    return $lockedUntil !== null ? LOGIN_LOCK_SECONDS : 0;
}
function login_clear_attempts(PDO $pdo, string $key): void {
    ensure_login_lockouts_table($pdo);
    $pdo->prepare('DELETE FROM login_lockouts WHERE identity_key = ?')->execute([$key]);
}
function current_user(): ?array {
    return isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : null;
}
function require_login(): array {
    $user = current_user();
    if (!$user) {
        header('Location: ' . url('login'));
        exit;
    }
    return $user;
}
function require_admin(): array {
    $user = require_login();
    if (!in_array(($user['role'] ?? ''), ['admin', 'super_admin'], true)) {
        flash('error', 'Halaman ini hanya dapat diakses oleh administrator.');
        redirect('dashboard');
    }
    return $user;
}
function require_active_school_admin(\PDO $pdo, ?array $user): ?array {
    if (!$user) return null;
    $stmt = $pdo->prepare('SELECT status, must_change_password FROM users WHERE id=?');
    $stmt->execute([$user['id']]);
    $account = $stmt->fetch();
    if (!$account || $account['status'] !== 'active') {
        unset($_SESSION['user']);
        session_regenerate_id(true);
        flash('error', ($user['role'] ?? '') === 'school_admin'
            ? 'Akun admin sekolah sedang dinonaktifkan. Hubungi Super Admin.'
            : 'Akun Anda sudah dinonaktifkan atau dihapus. Hubungi administrator jika ini tidak sesuai.');
        redirect('login');
    }
    if (($user['role'] ?? '') === 'school_admin') {
        $user['must_change_password'] = (int)$account['must_change_password'];
        $_SESSION['user']['must_change_password'] = $user['must_change_password'];
    }
    return $user;
}
function approval_schema_ready(\PDO $pdo): bool {
    $columns = $pdo->query('SHOW COLUMNS FROM lesson_progress')->fetchAll();
    $types = [];
    foreach ($columns as $column) {
        $types[$column['Field']] = $column['Type'];
    }
    return isset($types['submitted_at'], $types['reviewed_by'], $types['reviewed_at'], $types['review_note'], $types['evidence_image'], $types['status'])
        && str_contains($types['status'], "'pending'")
        && str_contains($types['status'], "'rejected'");
}
function practice_schema_ready(\PDO $pdo): bool {
    foreach ($pdo->query('SHOW COLUMNS FROM lesson_progress')->fetchAll() as $column) {
        if ($column['Field'] === 'submitted_code') return true;
    }
    return false;
}
function learning_activity_schema_ready(\PDO $pdo): bool {
    foreach ($pdo->query('SHOW COLUMNS FROM enrollments')->fetchAll() as $column) {
        if ($column['Field'] === 'last_activity_at') return true;
    }
    return false;
}
function course_prerequisite(string $courseSlug): ?array {
    $prerequisites = [
        'css-dasar' => ['slug' => 'html-dasar', 'title' => 'HTML Dasar'],
        'javascript-dasar' => ['slug' => 'css-dasar', 'title' => 'CSS Dasar dan Layout'],
        'php-native-mysql' => ['slug' => 'javascript-dasar', 'title' => 'JavaScript Dasar dan Interaktif'],
        'logika-pemrograman' => ['slug' => 'javascript-dasar', 'title' => 'JavaScript Dasar dan Interaktif'],
        'php-oop' => ['slug' => 'logika-pemrograman', 'title' => 'Logika Pemrograman'],
        'design-patterns-php' => ['slug' => 'php-oop', 'title' => 'PHP OOP'],
        'python-dasar' => ['slug' => 'design-patterns-php', 'title' => 'Design Patterns di PHP'],
    ];

    return $prerequisites[$courseSlug] ?? null;
}
function course_prerequisite_locked(\PDO $pdo, int $userId, string $courseSlug): ?array {
    $prerequisite = course_prerequisite($courseSlug);
    if ($prerequisite === null) {
        return null;
    }

    if (school_course_unlocks_schema_ready($pdo)) {
        $unlockStmt = $pdo->prepare('SELECT 1 FROM school_course_unlocks scu JOIN courses c ON c.id = scu.course_id JOIN users us ON us.school_id = scu.school_id WHERE us.id = ? AND c.slug = ? LIMIT 1');
        $unlockStmt->execute([$userId, $courseSlug]);
        if ($unlockStmt->fetchColumn() !== false) {
            return null;
        }
    }

    $stmt = $pdo->prepare(
        'SELECT 1
         FROM enrollments e
         JOIN courses c ON c.id = e.course_id
         WHERE e.user_id = ?
           AND c.slug = ?
           AND e.status = ?
         LIMIT 1'
    );
    $stmt->execute([$userId, $prerequisite['slug'], 'completed']);

    return $stmt->fetchColumn() !== false ? null : $prerequisite;
}
function school_admin_schema_ready(\PDO $pdo): bool {
    $tables = $pdo->query("SHOW TABLES LIKE 'schools'")->fetchColumn();
    if (!$tables) return false;
    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll() as $column) {
        $columns[$column['Field']] = $column['Type'];
    }
    return isset($columns['school_id'], $columns['role'])
        && str_contains($columns['role'], "'school_admin'");
}
function school_class_schema_ready(\PDO $pdo): bool {
    if (!$pdo->query("SHOW TABLES LIKE 'school_classes'")->fetchColumn()) return false;
    foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll() as $column) {
        if ($column['Field'] === 'class_id') return true;
    }
    return false;
}
function student_grade_schema_ready(\PDO $pdo): bool {
    foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll() as $column) {
        if ($column['Field'] === 'grade_level') return true;
    }
    return false;
}
function school_student_promotions_schema_ready(\PDO $pdo): bool {
    if (!$pdo->query("SHOW TABLES LIKE 'school_grade_promotions'")->fetchColumn()
        || !$pdo->query("SHOW TABLES LIKE 'school_student_grade_history'")->fetchColumn()) {
        return false;
    }
    foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll() as $column) {
        if ($column['Field'] === 'school_student_status') return true;
    }
    return false;
}
function school_chat_schema_ready(\PDO $pdo): bool {
    return (bool)$pdo->query("SHOW TABLES LIKE 'school_chat_threads'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'school_chat_messages'")->fetchColumn();
}
function school_chat_clear_schema_ready(\PDO $pdo): bool {
    return (bool)$pdo->query("SHOW TABLES LIKE 'school_chat_clear_state'")->fetchColumn();
}
function ensure_school_course_unlocks_table(\PDO $pdo): bool {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS school_course_unlocks (
            school_id INT UNSIGNED NOT NULL,
            course_id INT UNSIGNED NOT NULL,
            unlocked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (school_id, course_id),
            KEY idx_school_course_unlocks_course (course_id),
            CONSTRAINT fk_school_course_unlocks_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_school_course_unlocks_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        return true;
    } catch (\Throwable $exception) {
        \App\Core\Logger::error('Tabel buka kunci modul gagal dibuat', ['message' => $exception->getMessage()]);
        return false;
    }
}
function school_course_unlocks_schema_ready(\PDO $pdo): bool {
    return (bool)$pdo->query("SHOW TABLES LIKE 'school_course_unlocks'")->fetchColumn();
}
function school_course_visibility_schema_ready(\PDO $pdo): bool {
    return (bool)$pdo->query("SHOW TABLES LIKE 'school_course_visibility'")->fetchColumn();
}
function school_course_visibility_clause(bool $schemaReady, string $courseAlias = 'c'): string {
    if (!$schemaReady) return '';
    return " AND NOT EXISTS (SELECT 1 FROM school_course_visibility scv WHERE scv.course_id={$courseAlias}.id AND scv.school_id=(SELECT school_id FROM users WHERE id=?) AND scv.is_visible=0)";
}
function course_art_key(array $course): string {
    $slug = strtolower((string)($course['slug'] ?? ''));
    $language = strtolower((string)($course['language'] ?? ''));
    if (str_contains($slug, 'html') || $language === 'html') return 'html';
    if (str_contains($slug, 'css') || $language === 'css') return 'css';
    if (str_contains($slug, 'javascript') || $language === 'javascript') return 'javascript';
    if (str_contains($slug, 'python') || $language === 'python') return 'python';
    if (str_contains($slug, 'php') || $language === 'php') return 'php';
    if (str_contains($slug, 'logika') || str_contains($slug, 'algoritma')) return 'logic';
    return 'code';
}
function store_lesson_evidence(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $message = match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Ukuran foto maksimal 5 MB.',
            UPLOAD_ERR_NO_FILE => 'Pilih foto hasil tugas sebelum mengirim.',
            default => 'Foto gagal diunggah. Silakan pilih ulang.',
        };
        throw new \RuntimeException($message);
    }
    if (!isset($file['tmp_name'], $file['size']) || (int)$file['size'] < 1 || (int)$file['size'] > 5 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
        throw new \RuntimeException('Foto tidak valid atau ukurannya melebihi 5 MB.');
    }

    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime])) {
        throw new \RuntimeException('Format foto harus JPG, PNG, atau WebP.');
    }

    $relativePath = 'uploads/submissions/' . bin2hex(random_bytes(20)) . '.' . $extensions[$mime];
    $directory = BASE_PATH . '/storage/uploads/submissions';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new \RuntimeException('Folder penyimpanan foto tidak dapat dibuat.');
    }
    if (!move_uploaded_file($file['tmp_name'], BASE_PATH . '/storage/' . $relativePath)) {
        throw new \RuntimeException('Foto gagal disimpan. Periksa izin folder storage.');
    }
    return $relativePath;
}
function store_profile_avatar(array $file): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $message = match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Ukuran foto profil maksimal 5 MB.',
            UPLOAD_ERR_NO_FILE => 'Pilih foto profil terlebih dahulu.',
            default => 'Foto profil gagal diunggah. Silakan pilih ulang.',
        };
        throw new \RuntimeException($message);
    }
    if (!isset($file['tmp_name'], $file['size']) || (int)$file['size'] < 1 || (int)$file['size'] > 5 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
        throw new \RuntimeException('Foto profil tidak valid atau ukurannya melebihi 5 MB.');
    }

    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || !getimagesize($file['tmp_name'])) {
        throw new \RuntimeException('Format foto profil harus JPG, PNG, atau WebP yang valid.');
    }

    $relativePath = 'uploads/profiles/' . bin2hex(random_bytes(20)) . '.' . $extensions[$mime];
    $directory = BASE_PATH . '/storage/uploads/profiles';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new \RuntimeException('Folder penyimpanan foto profil tidak dapat dibuat.');
    }
    if (!move_uploaded_file($file['tmp_name'], BASE_PATH . '/storage/' . $relativePath)) {
        throw new \RuntimeException('Foto profil gagal disimpan. Periksa izin folder storage.');
    }
    return $relativePath;
}
function store_profile_avatar_base64(string $base64Data): string {
    if (!preg_match('~^data:image/(jpeg|png|webp);base64,(.+)$~', $base64Data, $matches)) {
        throw new \RuntimeException('Format foto profil harus JPG, PNG, atau WebP.');
    }
    $mime = 'image/' . $matches[1];
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $extension = $extensions[$mime] ?? 'jpg';
    $binary = base64_decode($matches[2], true);
    if ($binary === false || strlen($binary) < 1 || strlen($binary) > 5 * 1024 * 1024) {
        throw new \RuntimeException('Foto profil tidak valid atau ukurannya melebihi 5 MB.');
    }
    if (!@getimagesizefromstring($binary)) {
        throw new \RuntimeException('Format foto profil harus JPG, PNG, atau WebP yang valid.');
    }
    $relativePath = 'uploads/profiles/' . bin2hex(random_bytes(20)) . '.' . $extension;
    $directory = BASE_PATH . '/storage/uploads/profiles';
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        throw new \RuntimeException('Folder penyimpanan foto profil tidak dapat dibuat.');
    }
    if (file_put_contents(BASE_PATH . '/storage/' . $relativePath, $binary) === false) {
        throw new \RuntimeException('Foto profil gagal disimpan. Periksa izin folder storage.');
    }
    return $relativePath;
}
function delete_profile_avatar(?string $relativePath): void {
    if (!$relativePath || !preg_match('~^uploads/profiles/[a-f0-9]{40}\.(jpg|png|webp)$~', $relativePath)) return;
    $path = BASE_PATH . '/storage/' . $relativePath;
    if (is_file($path) && !unlink($path)) {
        \App\Core\Logger::error('Foto profil lama gagal dihapus', ['path' => $relativePath]);
    }
}
function delete_lesson_evidence(?string $relativePath): void {
    if (!$relativePath || !preg_match('~^uploads/submissions/[a-f0-9]{40}\.(jpg|png|webp)$~', $relativePath)) return;
    $path = BASE_PATH . '/storage/' . $relativePath;
    if (is_file($path) && !unlink($path)) {
        \App\Core\Logger::error('Foto hasil tugas lama gagal dihapus', ['path' => $relativePath]);
    }
}
function flash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}
function redirect(string $page, array $params = []): never {
    header('Location: ' . url($page, $params));
    exit;
}
function chat_rooms_schema_ready(\PDO $pdo): bool {
    foreach (['chat_rooms', 'chat_room_members', 'chat_room_messages'] as $table) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        if ((int)$stmt->fetchColumn() === 0) {
            return false;
        }
    }
    return true;
}
/** ID sekolah pengguna aktif (siswa/admin). 0 jika tidak berlaku. */
/** Avatar pengguna: foto profil jika ada, jika tidak huruf awal nama. */
function chat_avatar_html(int $userId, ?string $avatar, string $name, string $wrapClass): string {
    $clean = trim($name) !== '' ? trim($name) : '?';
    $letter = htmlspecialchars(mb_strtoupper(mb_substr($clean, 0, 1)), ENT_QUOTES, 'UTF-8');
    $html = '<span class="' . $wrapClass . '">' . $letter;
    if ($avatar !== null && $avatar !== '') {
        $src = htmlspecialchars(url('profile-image', ['user_id' => $userId]), ENT_QUOTES, 'UTF-8');
        $html .= '<img src="' . $src . '" alt="" loading="lazy" onerror="this.remove()">';
    }
    return $html . '</span>';
}
function chat_user_school_id(\PDO $pdo, int $userId): int {
    $stmt = $pdo->prepare("SELECT school_id FROM users WHERE id=? AND status='active' AND role IN ('user','school_admin')");
    $stmt->execute([$userId]);
    return (int)($stmt->fetchColumn() ?: 0);
}
function chat_ensure_room(\PDO $pdo, int $schoolId, string $roomKey, string $kind, ?string $title): int {
    $pdo->prepare('INSERT IGNORE INTO chat_rooms (school_id, room_key, kind, title) VALUES (?, ?, ?, ?)')
        ->execute([$schoolId, $roomKey, $kind, $title]);
    $stmt = $pdo->prepare('SELECT id FROM chat_rooms WHERE school_id=? AND room_key=?');
    $stmt->execute([$schoolId, $roomKey]);
    return (int)$stmt->fetchColumn();
}
/** Anggota baru mulai dari pesan terakhir, sehingga riwayat lama tidak dihitung sebagai belum dibaca. */
function chat_join_room(\PDO $pdo, int $roomId, int $userId): void {
    $pdo->prepare('INSERT IGNORE INTO chat_room_members (room_id, user_id, last_read_id) SELECT ?, ?, COALESCE(MAX(id), 0) FROM chat_room_messages WHERE room_id=?')
        ->execute([$roomId, $userId, $roomId]);
}
/** Membuka (atau membuat) chat pribadi dua pengguna dalam satu sekolah. 0 jika tidak valid. */
function chat_direct_room(\PDO $pdo, int $schoolId, int $userId, int $peerId): int {
    if ($userId === $peerId) {
        return 0;
    }
    $stmt = $pdo->prepare("SELECT id FROM users WHERE id=? AND school_id=? AND status='active' AND role IN ('user','school_admin')");
    $stmt->execute([$peerId, $schoolId]);
    if (!$stmt->fetchColumn()) {
        return 0;
    }
    $roomId = chat_ensure_room($pdo, $schoolId, 'dm:' . min($userId, $peerId) . ':' . max($userId, $peerId), 'direct', null);
    chat_join_room($pdo, $roomId, $userId);
    chat_join_room($pdo, $roomId, $peerId);
    return $roomId;
}
/** Ruang yang boleh diakses pengguna: grup sekolah, atau chat pribadi yang dia ikuti. */
function chat_room_for_user(\PDO $pdo, int $roomId, int $userId, int $schoolId): ?array {
    $stmt = $pdo->prepare('SELECT id, kind FROM chat_rooms WHERE id=? AND school_id=?');
    $stmt->execute([$roomId, $schoolId]);
    $room = $stmt->fetch();
    if (!$room) {
        return null;
    }
    if ($room['kind'] === 'group') {
        chat_join_room($pdo, $roomId, $userId);
        return $room;
    }
    $stmt = $pdo->prepare('SELECT 1 FROM chat_room_members WHERE room_id=? AND user_id=?');
    $stmt->execute([$roomId, $userId]);
    return $stmt->fetchColumn() ? $room : null;
}
function chat_is_ajax(): bool {
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}
function chat_json(array $payload, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
/** Gagal kirim: JSON untuk permintaan AJAX, flash + redirect untuk permintaan biasa. */
function chat_fail(bool $ajax, string $message, int $roomId): never {
    if ($ajax) {
        chat_json(['ok' => false, 'error' => $message], 422);
    }
    flash('error', $message);
    redirect('chat', $roomId > 0 ? ['room_id' => $roomId] : []);
}
const SUB_SETTING_DEFAULTS = ['trial_days' => 14, 'price_monthly' => 20000, 'price_semester' => 100000, 'price_yearly' => 195000];
const SUB_PLAN_MONTHS = ['monthly' => 1, 'semester' => 6, 'yearly' => 12];
const SUB_PLAN_LABELS = ['monthly' => 'Bulanan', 'semester' => '6 bulan', 'yearly' => 'Tahunan'];

function ensure_subscription_tables(\PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
            setting_key VARCHAR(60) NOT NULL,
            setting_value VARCHAR(255) NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (setting_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS school_subscriptions (
            school_id INT UNSIGNED NOT NULL,
            plan VARCHAR(20) NULL,
            ends_at DATETIME NOT NULL,
            last_due_notice_on DATE NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (school_id),
            CONSTRAINT fk_school_subscriptions_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_logs (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            school_id INT UNSIGNED NOT NULL,
            action VARCHAR(40) NOT NULL,
            detail VARCHAR(255) NULL,
            actor_id INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_subscription_logs_school (school_id, created_at),
            CONSTRAINT fk_subscription_logs_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_payments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            school_id INT UNSIGNED NOT NULL,
            submitted_by INT UNSIGNED NULL,
            plan VARCHAR(20) NOT NULL,
            message VARCHAR(500) NULL,
            proof_path VARCHAR(255) NOT NULL,
            status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            review_note VARCHAR(255) NULL,
            reviewed_by INT UNSIGNED NULL,
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_subscription_payments_status (status, created_at),
            KEY idx_subscription_payments_school (school_id, created_at),
            CONSTRAINT fk_subscription_payments_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $hiddenCol = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'subscription_payments' AND column_name = 'hidden_for_school'")->fetchColumn();
        if ((int)$hiddenCol === 0) {
            $pdo->exec("ALTER TABLE subscription_payments ADD COLUMN hidden_for_school TINYINT(1) NOT NULL DEFAULT 0");
        }
        $pdo->exec("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('trial_days', '14'), ('price_monthly', '20000'), ('price_semester', '100000'), ('price_yearly', '195000')");
        $ready = true;
    } catch (\Throwable $exception) {
        \App\Core\Logger::error('Tabel langganan gagal disiapkan', ['message' => $exception->getMessage()]);
        $ready = false;
    }
    return $ready;
}
function sub_setting(\PDO $pdo, string $key): int {
    $stmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? (int)SUB_SETTING_DEFAULTS[$key] : (int)$value;
}
function sub_save_setting(\PDO $pdo, string $key, int $value): void {
    $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([$key, (string)$value]);
}
function sub_log(\PDO $pdo, int $schoolId, string $action, string $detail, ?int $actorId): void {
    $pdo->prepare('INSERT INTO subscription_logs (school_id, action, detail, actor_id) VALUES (?, ?, ?, ?)')
        ->execute([$schoolId, $action, mb_substr($detail, 0, 255), $actorId]);
}
/** Status langganan sekolah. Sekolah baru otomatis mendapat masa coba sesuai pengaturan default. */
function sub_get_school(\PDO $pdo, int $schoolId): array {
    ensure_subscription_tables($pdo);
    $trialDays = sub_setting($pdo, 'trial_days');
    $pdo->prepare('INSERT IGNORE INTO school_subscriptions (school_id, plan, ends_at) VALUES (?, NULL, DATE_ADD(NOW(), INTERVAL ' . (int)$trialDays . ' DAY))')
        ->execute([$schoolId]);
    $stmt = $pdo->prepare('SELECT plan, ends_at, last_due_notice_on FROM school_subscriptions WHERE school_id=?');
    $stmt->execute([$schoolId]);
    $row = $stmt->fetch() ?: ['plan' => null, 'ends_at' => date('Y-m-d H:i:s'), 'last_due_notice_on' => null];
    $endsTs = (int)strtotime((string)$row['ends_at']);
    $status = $endsTs <= time() ? 'expired' : (($row['plan'] ?? null) ? 'active' : 'trial');
    return [
        'school_id' => $schoolId,
        'plan' => $row['plan'] ?? null,
        'ends_at' => (string)$row['ends_at'],
        'ends_ts' => $endsTs,
        'status' => $status,
        'days_left' => max(0, (int)ceil(($endsTs - time()) / 86400)),
        'last_due_notice_on' => $row['last_due_notice_on'] ?? null,
    ];
}
function sub_school_open(\PDO $pdo, int $schoolId): bool {
    return sub_get_school($pdo, $schoolId)['status'] !== 'expired';
}
/** Pengguna boleh mendaftar/ikut kursus baru jika sekolahnya masih aktif. Pengguna tanpa sekolah tidak dibatasi. */
function sub_user_school_open(\PDO $pdo, int $userId): bool {
    $stmt = $pdo->prepare('SELECT school_id FROM users WHERE id=?');
    $stmt->execute([$userId]);
    $schoolId = (int)($stmt->fetchColumn() ?: 0);
    return $schoolId === 0 ? true : sub_school_open($pdo, $schoolId);
}
/** Informasi pembayaran yang diatur super admin. */
function sub_payment_info(\PDO $pdo): array {
    ensure_subscription_tables($pdo);
    $get = function (string $key) use ($pdo): string {
        $stmt = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
        $stmt->execute([$key]);
        return (string)($stmt->fetchColumn() ?: '');
    };
    return [
        'bank' => $get('payment_bank'),
        'account_number' => $get('payment_account_number'),
        'account_name' => $get('payment_account_name'),
        'qr' => $get('payment_qr'),
    ];
}
function sub_save_text_setting(\PDO $pdo, string $key, string $value): void {
    $pdo->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([$key, $value]);
}
/** Menambah masa langganan sesuai paket, mulai dari tanggal berakhir (atau sekarang jika sudah habis). */
function sub_extend(\PDO $pdo, int $schoolId, string $plan, ?int $actorId, string $logAction): string {
    $current = sub_get_school($pdo, $schoolId);
    $base = max(time(), (int)$current['ends_ts']);
    $newEnds = date('Y-m-d H:i:s', strtotime('+' . SUB_PLAN_MONTHS[$plan] . ' months', $base));
    $pdo->prepare('UPDATE school_subscriptions SET plan=?, ends_at=?, last_due_notice_on=NULL WHERE school_id=?')
        ->execute([$plan, $newEnds, $schoolId]);
    sub_log($pdo, $schoolId, $logAction, 'Paket ' . SUB_PLAN_LABELS[$plan] . ' sampai ' . $newEnds, $actorId);
    return $newEnds;
}
function sub_pending_proof(\PDO $pdo, int $schoolId): bool {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM subscription_payments WHERE school_id=? AND status='pending'");
    $stmt->execute([$schoolId]);
    return (int)$stmt->fetchColumn() > 0;
}
function sub_recent_proofs(\PDO $pdo, int $schoolId, int $limit = 4): array {
    $stmt = $pdo->prepare('SELECT id, plan, status, review_note, created_at FROM subscription_payments WHERE school_id=? AND hidden_for_school=0 ORDER BY id DESC LIMIT ' . (int)$limit);
    $stmt->execute([$schoolId]);
    return $stmt->fetchAll();
}
function sub_notify(\PDO $pdo, int $userId, string $title, string $message, string $type): void {
    $pdo->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)')
        ->execute([$userId, $title, mb_substr($message, 0, 500), $type]);
}
function sub_status_label(string $status): string {
    return ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'][$status] ?? $status;
}
/** Notifikasi pengingat hanya dikirim sekali, pada tanggal jatuh tempo. */
function sub_due_notice(\PDO $pdo, int $adminId, int $schoolId): void {
    $sub = sub_get_school($pdo, $schoolId);
    $today = date('Y-m-d');
    if (substr($sub['ends_at'], 0, 10) !== $today) return;
    if ($sub['last_due_notice_on'] === $today) return;
    $pdo->prepare('UPDATE school_subscriptions SET last_due_notice_on=? WHERE school_id=?')->execute([$today, $schoolId]);
    $pdo->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)')->execute([
        $adminId,
        'Masa langganan jatuh tempo hari ini',
        'Langganan CodeMif untuk sekolah Anda jatuh tempo hari ini. Perpanjang agar siswa tetap bisa mendaftar dan mengikuti kursus baru.',
        'warning',
    ]);
}
function redirect_tutor_chat(int $courseId): never {
    header('Location: ' . url('ai-tutor', ['course_id' => $courseId]) . '#tutor-chat');
    exit;
}
function send_tutor_stream_event(array $event): void {
    echo json_encode($event, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    flush();
}
function send_tutor_stream_error(int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: application/x-ndjson; charset=utf-8');
    send_tutor_stream_event(['type' => 'error', 'message' => $message]);
    exit;
}
function lesson_text(string $text): string {
    $text = e($text);
    $text = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $text);
    $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
    return nl2br($text);
}
function ensure_learning_paths(\PDO $pdo): void {
    $slugs = ['css-dasar', 'javascript-dasar', 'php-native-mysql', 'python-dasar'];
    $existingLearningSlugs = array_slice($slugs, 0, 3);
    $placeholders = implode(',', array_fill(0, count($slugs), '?'));
    $learningPlaceholders = implode(',', array_fill(0, count($existingLearningSlugs), '?'));
    $checkPaths = static function () use ($pdo, $placeholders, $slugs, $learningPlaceholders, $existingLearningSlugs): array {
        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT c.id), COUNT(DISTINCT CASE WHEN c.slug IN ({$learningPlaceholders}) THEN m.id END), COUNT(DISTINCT CASE WHEN c.slug IN ({$learningPlaceholders}) THEN l.id END) FROM courses c LEFT JOIN modules m ON m.course_id=c.id LEFT JOIN lessons l ON l.module_id=m.id WHERE c.slug IN ({$placeholders})");
        $stmt->execute(array_merge($existingLearningSlugs, $existingLearningSlugs, $slugs));
        return $stmt->fetch(\PDO::FETCH_NUM);
    };
    $totals = $checkPaths();
    if ((int)$totals[0] >= 4 && (int)$totals[1] >= 9 && (int)$totals[2] >= 18) return;

    $seedPath = BASE_PATH . '/database/seed_learning_paths.sql';
    $seed = file_get_contents($seedPath);
    if ($seed === false) {
        throw new \RuntimeException('File data kursus baru tidak dapat dibaca.');
    }
    $seed = preg_replace('/\AUSE\s+`codenexa_db`;\s*SET\s+NAMES\s+utf8mb4;\s*/i', '', $seed, 1);
    $statements = preg_split('/^-- CODE NEXA SEED STATEMENT\s*$/m', $seed);
    if ($statements === false || count($statements) !== 6) {
        throw new \RuntimeException('Format file data kursus baru tidak valid.');
    }

    $pdo->beginTransaction();
    try {
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement !== '') $pdo->exec($statement);
        }
        $totals = $checkPaths();
        if ((int)$totals[0] < 4 || (int)$totals[1] < 9 || (int)$totals[2] < 18) {
            throw new \RuntimeException('Kategori Web Frontend atau Web Backend tidak ditemukan. Impor seed.sql terlebih dahulu.');
        }
        $pdo->commit();
    } catch (\Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $exception;
    }
}

$page = (string)($_GET['page'] ?? (current_user() ? 'dashboard' : 'login'));
$allowedPages = ['login','register','logout','dashboard','courses','profile','learn','admin','ai-tutor','certificate','change-password','school-admins','school-admin','school-class','school-student','chat','submission-image','profile-image','registration-options'];
if (!in_array($page, $allowedPages, true)) $page = 'dashboard';
$errors = [];
$loginLockRemaining = 0;
if ($page === 'login' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $savedLoginLockKey = $_SESSION['login_lockout_key'] ?? null;
    if (is_string($savedLoginLockKey) && preg_match('/\A[a-f0-9]{64}\z/', $savedLoginLockKey) === 1) {
        $loginLockRemaining = login_lock_remaining($pdo, $savedLoginLockKey);
    }
    if ($loginLockRemaining === 0) {
        unset($_SESSION['login_lockout_key']);
    }
}
$schoolClassSchemaReady = school_class_schema_ready($pdo);
$studentGradeSchemaReady = student_grade_schema_ready($pdo);
$schoolStudentPromotionSchemaReady = school_student_promotions_schema_ready($pdo);
$schoolCourseVisibilitySchemaReady = school_course_visibility_schema_ready($pdo);
$registrationSchools = [];
$registrationClasses = [];
if ($page === 'register' && $schoolClassSchemaReady) {
    $registrationSchools = $pdo->query("SELECT s.id, s.name, (SELECT u.full_name FROM users u WHERE u.school_id=s.id AND u.role='school_admin' AND u.status='active' ORDER BY u.updated_at DESC, u.id DESC LIMIT 1) AS admin_name FROM schools s WHERE s.status='active' AND EXISTS (SELECT 1 FROM users active_admin WHERE active_admin.school_id=s.id AND active_admin.role='school_admin' AND active_admin.status='active') ORDER BY s.name")->fetchAll();
    $registrationClasses = $pdo->query("SELECT c.id, c.name, c.school_id FROM school_classes c JOIN schools s ON s.id=c.school_id WHERE c.status='active' AND s.status='active' AND EXISTS (SELECT 1 FROM users active_admin WHERE active_admin.school_id=s.id AND active_admin.role='school_admin' AND active_admin.status='active') ORDER BY s.name, c.name")->fetchAll();
}
if ($page === 'registration-options') {
    if (!$schoolClassSchemaReady) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Pilihan sekolah dan kelas belum tersedia. Jalankan database/migrate_school_classes.sql.']);
        exit;
    }
    $schools = $pdo->query("SELECT s.id, s.name, (SELECT u.full_name FROM users u WHERE u.school_id=s.id AND u.role='school_admin' AND u.status='active' ORDER BY u.updated_at DESC, u.id DESC LIMIT 1) AS admin_name FROM schools s WHERE s.status='active' AND EXISTS (SELECT 1 FROM users active_admin WHERE active_admin.school_id=s.id AND active_admin.role='school_admin' AND active_admin.status='active') ORDER BY s.name")->fetchAll();
    $classes = $pdo->query("SELECT c.id, c.name, c.school_id FROM school_classes c JOIN schools s ON s.id=c.school_id WHERE c.status='active' AND s.status='active' AND EXISTS (SELECT 1 FROM users active_admin WHERE active_admin.school_id=s.id AND active_admin.role='school_admin' AND active_admin.status='active') ORDER BY s.name, c.name")->fetchAll();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['schools' => $schools, 'classes' => $classes], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($page === 'submission-image') {
    require_admin();
    if (!approval_schema_ready($pdo)) {
        http_response_code(503);
        exit('Fitur foto hasil tugas belum aktif.');
    }
    $progressId = filter_input(INPUT_GET, 'progress_id', FILTER_VALIDATE_INT) ?: 0;
    $stmt = $pdo->prepare("SELECT evidence_image FROM lesson_progress WHERE id=? AND evidence_image IS NOT NULL");
    $stmt->execute([$progressId]);
    $relativePath = $stmt->fetchColumn();
    if (!$relativePath || !preg_match('~^uploads/submissions/[a-f0-9]{40}\.(jpg|png|webp)$~', $relativePath)) {
        http_response_code(404);
        exit('Foto hasil tugas tidak ditemukan.');
    }
    $imagePath = BASE_PATH . '/storage/' . $relativePath;
    if (!is_file($imagePath)) {
        http_response_code(404);
        exit('Foto hasil tugas tidak ditemukan.');
    }
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($imagePath);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        exit('Format foto tidak didukung.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($imagePath));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    readfile($imagePath);
    exit;
}
if ($page === 'profile-image') {
    $user = current_user();
    if (!$user) {
        http_response_code(401);
        exit('Silakan masuk untuk melihat foto profil.');
    }
    $userId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT) ?: 0;
    if ($userId > 0 && in_array($user['role'] ?? '', ['user', 'school_admin', 'admin', 'super_admin'], true)) {
        if (in_array($user['role'] ?? '', ['user', 'school_admin'], true)) {
            $stmt = $pdo->prepare("SELECT u.avatar FROM users u JOIN users me ON me.school_id=u.school_id WHERE me.id=? AND u.id=? AND u.role IN ('user','school_admin') AND u.status='active' LIMIT 1");
            $stmt->execute([$user['id'], $userId]);
        } else {
            $stmt = $pdo->prepare('SELECT avatar FROM users WHERE id=? AND role=? LIMIT 1');
            $stmt->execute([$userId, 'user']);
        }
        $relativePath = $stmt->fetchColumn();
    } else {
        $relativePath = $user['avatar'] ?? '';
    }
    if (!is_string($relativePath) || !preg_match('~^uploads/profiles/[a-f0-9]{40}\.(jpg|png|webp)$~', $relativePath)) {
        http_response_code(404);
        exit('Foto profil tidak ditemukan.');
    }
    $imagePath = BASE_PATH . '/storage/' . $relativePath;
    if (!is_file($imagePath)) {
        http_response_code(404);
        exit('Foto profil tidak ditemukan.');
    }
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($imagePath);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        exit('Format foto tidak didukung.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string)filesize($imagePath));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    readfile($imagePath);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $sessionUser = current_user();
    $sessionUser = require_active_school_admin($pdo, $sessionUser);
    if ($sessionUser && (int)($sessionUser['must_change_password'] ?? 0) === 1 && $action !== 'change_initial_password') {
        redirect('change-password');
    }

    if ($action === 'room_send') {
        $chatUser = require_login();
        $chatUserId = (int)$chatUser['id'];
        $chatAjax = chat_is_ajax();
        $roomId = filter_input(INPUT_POST, 'thread_id', FILTER_VALIDATE_INT) ?: 0;
        if (!chat_rooms_schema_ready($pdo)) {
            chat_fail($chatAjax, 'Fitur chat belum aktif. Jalankan database/migrate_chat_rooms.sql.', $roomId);
        }
        $schoolId = chat_user_school_id($pdo, $chatUserId);
        $room = ($schoolId && $roomId) ? chat_room_for_user($pdo, $roomId, $chatUserId, $schoolId) : null;
        if (!$room) {
            chat_fail($chatAjax, 'Ruang chat tidak ditemukan.', $roomId);
        }
        $body = trim((string)($_POST['message'] ?? ''));
        if ($body === '') {
            chat_fail($chatAjax, 'Pesan tidak boleh kosong.', $roomId);
        }
        if (mb_strlen($body) > 2000) {
            chat_fail($chatAjax, 'Pesan terlalu panjang. Maksimal 2000 karakter.', $roomId);
        }
        $now = microtime(true);
        if (!isset($_SESSION['room_send_times']) || !is_array($_SESSION['room_send_times'])) {
            $_SESSION['room_send_times'] = [];
        }
        $_SESSION['room_send_times'] = array_values(array_filter(
            $_SESSION['room_send_times'],
            static fn($time) => $now - (float)$time < 60
        ));
        if (!empty($_SESSION['room_last_sent_at']) && $now - (float)$_SESSION['room_last_sent_at'] < 0.5) {
            chat_fail($chatAjax, 'Pesan terkirim terlalu cepat. Tunggu sebentar.', $roomId);
        }
        if (count($_SESSION['room_send_times']) >= 10) {
            chat_fail($chatAjax, 'Terlalu banyak pesan dalam waktu singkat. Coba lagi sebentar.', $roomId);
        }
        try {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO chat_room_messages (room_id, sender_id, body) VALUES (?, ?, ?)')
                ->execute([$roomId, $chatUserId, $body]);
            $newMessageId = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE chat_rooms SET last_message_at=NOW() WHERE id=?')->execute([$roomId]);
            $pdo->prepare('UPDATE chat_room_members SET last_read_id=? WHERE room_id=? AND user_id=?')
                ->execute([$newMessageId, $roomId, $chatUserId]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            \App\Core\Logger::error('Pengiriman pesan chat gagal', ['error' => $exception->getMessage(), 'room_id' => $roomId]);
            chat_fail($chatAjax, 'Pesan gagal dikirim. Silakan coba kembali.', $roomId);
        }
        $_SESSION['room_send_times'][] = $now;
        $_SESSION['room_last_sent_at'] = $now;
        if ($chatAjax) {
            chat_json(['ok' => true, 'message' => [
                'id' => $newMessageId,
                'mine' => true,
                'name' => 'Kamu',
                'avatar' => '',
                'text' => $body,
                'time' => date('H:i'),
            ]]);
        }
        redirect('chat', ['room_id' => $roomId]);
    } elseif ($action === 'room_start') {
        $chatUser = require_login();
        $chatUserId = (int)$chatUser['id'];
        $schoolId = chat_user_school_id($pdo, $chatUserId);
        if (!$schoolId || !chat_rooms_schema_ready($pdo)) {
            flash('error', 'Fitur chat belum aktif. Jalankan database/migrate_chat_rooms.sql.');
            redirect('chat');
        }
        $username = ltrim(trim((string)($_POST['username'] ?? '')), '@');
        $peerId = 0;
        if ($username !== '') {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE username=? AND school_id=? AND status='active' AND role IN ('user','school_admin') AND id<>?");
            $stmt->execute([$username, $schoolId, $chatUserId]);
            $peerId = (int)($stmt->fetchColumn() ?: 0);
        }
        if (!$peerId) {
            flash('error', 'Username tidak ditemukan di sekolah ini.');
            redirect('chat');
        }
        $roomId = chat_direct_room($pdo, $schoolId, $chatUserId, $peerId);
        if (!$roomId) {
            flash('error', 'Chat pribadi tidak dapat dibuka.');
            redirect('chat');
        }
        redirect('chat', ['room_id' => $roomId]);
    } elseif ($action === 'room_clear') {
        $chatUser = require_login();
        $chatUserId = (int)$chatUser['id'];
        $roomId = filter_input(INPUT_POST, 'thread_id', FILTER_VALIDATE_INT) ?: 0;
        $schoolId = chat_user_school_id($pdo, $chatUserId);
        if ($schoolId && $roomId && chat_rooms_schema_ready($pdo) && chat_room_for_user($pdo, $roomId, $chatUserId, $schoolId)) {
            $pdo->prepare('UPDATE chat_room_members SET cleared_before_id=(SELECT COALESCE(MAX(id),0) FROM chat_room_messages WHERE room_id=?) WHERE room_id=? AND user_id=?')
                ->execute([$roomId, $roomId, $chatUserId]);
            flash('success', 'Riwayat chat dihapus dari tampilan Anda.');
        }
        redirect('chat', ['room_id' => $roomId]);
    } elseif ($action === 'chat_send') {
        $chatUser = require_login();
        if (!school_chat_schema_ready($pdo)) {
            flash('error', 'Tabel chat belum aktif. Jalankan database/migrate_chat.sql.');
            redirect('chat');
        }
        $body = trim((string)($_POST['message'] ?? ''));
        $threadId = filter_input(INPUT_POST, 'thread_id', FILTER_VALIDATE_INT) ?: 0;
        if ($body === '') {
            flash('error', 'Pesan tidak boleh kosong.');
            redirect('chat', $threadId ? ['thread_id' => $threadId] : []);
        }
        $body = mb_substr($body, 0, 2000);
        if (($chatUser['role'] ?? '') === 'school_admin') {
            $stmt = $pdo->prepare('SELECT t.id FROM school_chat_threads t JOIN users u ON u.id=? WHERE t.id=? AND t.school_id=u.school_id AND u.role=?');
            $stmt->execute([$chatUser['id'], $threadId, 'school_admin']);
        } elseif (($chatUser['role'] ?? '') === 'user') {
            $stmt = $pdo->prepare('SELECT t.id FROM school_chat_threads t JOIN users u ON u.id=? WHERE t.id=? AND t.school_id=u.school_id');
            $stmt->execute([$chatUser['id'], $threadId]);
        } else {
            $stmt = null;
        }
        if (!$stmt || !(int)$stmt->fetchColumn()) {
            flash('error', 'Percakapan tidak ditemukan.');
            redirect('chat');
        }

        $now = microtime(true);
        if (!isset($_SESSION['chat_send_times']) || !is_array($_SESSION['chat_send_times'])) {
            $_SESSION['chat_send_times'] = [];
        }
        $_SESSION['chat_send_times'] = array_values(array_filter(
            $_SESSION['chat_send_times'],
            static fn($sentAt): bool => is_numeric($sentAt) && ((float)$sentAt >= $now - 60)
        ));
        if (!empty($_SESSION['chat_last_sent_at']) && $now - (float)$_SESSION['chat_last_sent_at'] < 0.5) {
            flash('error', 'Pesan dikirim terlalu cepat. Tunggu setengah detik sebelum mengirim lagi.');
            redirect('chat', ['thread_id' => $threadId]);
        }
        if (count($_SESSION['chat_send_times']) >= 10) {
            flash('error', 'Batas pengiriman tercapai. Silakan coba lagi setelah satu menit.');
            redirect('chat', ['thread_id' => $threadId]);
        }
        $senderRole = ($chatUser['role'] === 'school_admin') ? 'school_admin' : 'user';
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO school_chat_messages (thread_id, sender_id, sender_role, message) VALUES (?, ?, ?, ?)');
            $stmt->execute([$threadId, $chatUser['id'], $senderRole, $body]);
            $pdo->prepare('UPDATE school_chat_threads SET last_message_at=NOW() WHERE id=?')->execute([$threadId]);
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\Logger::error('Pengiriman pesan chat gagal', ['error' => $exception->getMessage(), 'thread_id' => $threadId]);
            flash('error', 'Pesan gagal dikirim. Silakan coba lagi.');
            redirect('chat', ['thread_id' => $threadId]);
        }
        $_SESSION['chat_send_times'][] = $now;
        $_SESSION['chat_last_sent_at'] = $now;
        redirect('chat', ['thread_id' => $threadId]);
    } elseif ($action === 'chat_clear_history' || $action === 'chat_delete_thread') {
        $chatUser = require_login();
        if (!school_chat_schema_ready($pdo)) {
            flash('error', 'Tabel chat belum aktif.');
            redirect('chat');
        }
        if (!school_chat_clear_schema_ready($pdo)) {
            flash('error', 'Migrasi hapus chat belum dijalankan. Jalankan database/migrate_chat.sql.');
            redirect('chat');
        }
        $threadId = filter_input(INPUT_POST, 'thread_id', FILTER_VALIDATE_INT) ?: 0;
        $stmt = $pdo->prepare('SELECT t.id FROM school_chat_threads t JOIN users u ON u.id=? WHERE t.id=? AND t.school_id=u.school_id LIMIT 1');
        $stmt->execute([$chatUser['id'], $threadId]);
        if (!$stmt->fetchColumn()) {
            flash('error', 'Percakapan tidak ditemukan.');
            redirect('chat');
        }
        $stmt = $pdo->prepare("INSERT INTO school_chat_clear_state (thread_id, user_id, cleared_at)
            VALUES (?, ?, NOW(6))
            ON DUPLICATE KEY UPDATE cleared_at=NOW(6), updated_at=CURRENT_TIMESTAMP");
        $stmt->execute([$threadId, $chatUser['id']]);
        flash('success', 'Riwayat chat berhasil dihapus untuk akun Anda.');
        redirect('chat');
    } elseif ($action === 'chat_mark_read') {
        $chatUser = require_login();
        $threadId = filter_input(INPUT_POST, 'thread_id', FILTER_VALIDATE_INT) ?: 0;
        if (school_chat_schema_ready($pdo) && $threadId) {
            $pdo->prepare("UPDATE school_chat_messages m JOIN school_chat_threads t ON t.id=m.thread_id SET m.is_read=1 WHERE m.thread_id=? AND m.sender_id<>? AND ((?='school_admin' AND t.admin_id=?) OR (?='user' AND t.student_id=?))")->execute([$threadId, $chatUser['id'], $chatUser['role'], $chatUser['id'], $chatUser['role'], $chatUser['id']]);
        }
        redirect('chat', ['thread_id' => $threadId]);
    } elseif ($action === 'admin_toggle_user_status') {
        $admin = require_login();
        $isGlobalAdmin = in_array(($admin['role'] ?? ''), ['admin', 'super_admin'], true);
        $isSchoolAdmin = ($admin['role'] ?? '') === 'school_admin';
        if (!$isGlobalAdmin && !$isSchoolAdmin) {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh administrator.');
        }
        $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT) ?: 0;
        $isAlumni = (string)($_POST['student_group'] ?? '') === 'alumni';
        $returnPage = $isSchoolAdmin ? 'school-class' : 'admin';
        $returnParams = [];
        if ($isSchoolAdmin) {
            $classId = filter_var($_POST['class_id'] ?? '', FILTER_VALIDATE_INT);
            if (!$classId || $classId < 1) {
                flash('error', 'Kelas yang dipilih tidak valid.');
                redirect('school-admin');
            }
            $returnParams = ['class_id' => $classId];
            if ($isAlumni) {
                if (!$schoolStudentPromotionSchemaReady) {
                    flash('error', 'Fitur pengelolaan alumni belum aktif.');
                    redirect($returnPage, $returnParams);
                }
                $returnParams['grade'] = 'alumni';
            }
        }
        if (!$targetId || $targetId === (int)$admin['id']) {
            flash('error', 'Akun yang sedang digunakan tidak dapat dinonaktifkan.');
        } elseif ($isSchoolAdmin && $isAlumni) {
            $stmt = $pdo->prepare("UPDATE users u JOIN users a ON a.id=? AND a.school_id=u.school_id AND a.role='school_admin' AND a.status='active' JOIN school_student_grade_history h ON h.user_id=u.id AND h.school_id=u.school_id AND h.class_id=? AND h.grade_level='XII' JOIN school_classes c ON c.id=h.class_id AND c.school_id=h.school_id SET u.status=IF(u.status='active','suspended','active') WHERE u.id=? AND u.role='user' AND u.school_student_status='graduated'");
            $stmt->execute([$admin['id'], $classId, $targetId]);
            flash($stmt->rowCount() ? 'success' : 'error', $stmt->rowCount()
                ? 'Status akun alumni berhasil diperbarui.'
                : 'Akun alumni tidak ditemukan pada kelas/sekolah Anda.');
        } elseif ($isSchoolAdmin) {
            $stmt = $pdo->prepare("UPDATE users u JOIN school_classes c ON c.id=u.class_id AND c.school_id=u.school_id JOIN users a ON a.school_id=u.school_id AND a.id=? AND a.role='school_admin' AND a.status='active' SET u.status=IF(u.status='active','suspended','active') WHERE u.id=? AND u.role='user' AND c.id=?");
            $stmt->execute([$admin['id'], $targetId, $classId]);
            flash($stmt->rowCount() ? 'success' : 'error', $stmt->rowCount()
                ? 'Status akun siswa berhasil diperbarui.'
                : 'Akun siswa tidak ditemukan pada kelas/sekolah Anda.');
        } else {
            $stmt = $pdo->prepare("UPDATE users SET status = IF(status = 'active', 'suspended', 'active') WHERE id = ? AND role = 'user'");
            $stmt->execute([$targetId]);
            flash('success', $stmt->rowCount() ? 'Status pengguna berhasil diperbarui.' : 'Pengguna tidak ditemukan atau tidak dapat diubah.');
        }
        redirect($returnPage, $returnParams);
    } elseif ($action === 'admin_delete_user') {
        $admin = require_login();
        $isGlobalAdmin = in_array(($admin['role'] ?? ''), ['admin', 'super_admin'], true);
        $isSchoolAdmin = ($admin['role'] ?? '') === 'school_admin';
        if (!$isGlobalAdmin && !$isSchoolAdmin) {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh administrator.');
        }
        $targetId = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT) ?: 0;
        $isAlumni = (string)($_POST['student_group'] ?? '') === 'alumni';
        $returnPage = $isSchoolAdmin ? 'school-class' : 'admin';
        $returnParams = [];
        if ($isSchoolAdmin) {
            $classId = filter_var($_POST['class_id'] ?? '', FILTER_VALIDATE_INT);
            if (!$classId || $classId < 1) {
                flash('error', 'Kelas yang dipilih tidak valid.');
                redirect('school-admin');
            }
            $returnParams = ['class_id' => $classId];
            if ($isAlumni) {
                if (!$schoolStudentPromotionSchemaReady) {
                    flash('error', 'Fitur pengelolaan alumni belum aktif.');
                    redirect($returnPage, $returnParams);
                }
                $returnParams['grade'] = 'alumni';
            }
        }
        if (!$targetId || $targetId === (int)$admin['id']) {
            flash('error', 'Akun yang dipilih tidak valid untuk dihapus.');
            redirect($returnPage, $returnParams);
        }
        try {
            $pdo->beginTransaction();
            if ($isSchoolAdmin && $isAlumni) {
                $stmt = $pdo->prepare("SELECT u.id, u.avatar FROM users u JOIN users a ON a.id=? AND a.school_id=u.school_id AND a.role='school_admin' AND a.status='active' JOIN school_student_grade_history h ON h.user_id=u.id AND h.school_id=u.school_id AND h.class_id=? AND h.grade_level='XII' JOIN school_classes c ON c.id=h.class_id AND c.school_id=h.school_id WHERE u.id=? AND u.role='user' AND u.school_student_status='graduated' FOR UPDATE");
                $stmt->execute([$admin['id'], $classId, $targetId]);
            } elseif ($isSchoolAdmin) {
                $stmt = $pdo->prepare("SELECT u.id, u.avatar FROM users u JOIN school_classes c ON c.id=u.class_id AND c.school_id=u.school_id JOIN users a ON a.school_id=u.school_id AND a.id=? AND a.role='school_admin' AND a.status='active' WHERE u.id=? AND u.role='user' AND c.id=? FOR UPDATE");
                $stmt->execute([$admin['id'], $targetId, $classId]);
            } else {
                $stmt = $pdo->prepare("SELECT id, avatar FROM users WHERE id=? AND role='user' FOR UPDATE");
                $stmt->execute([$targetId]);
            }
            $targetUser = $stmt->fetch();
            if (!$targetUser) {
                $pdo->rollBack();
                flash('error', 'Akun tidak ditemukan atau berada di luar kewenangan Anda.');
                redirect($returnPage, $returnParams);
            }
            $stmt = $pdo->prepare('SELECT evidence_image FROM lesson_progress WHERE user_id=? AND evidence_image IS NOT NULL');
            $stmt->execute([$targetId]);
            $evidencePaths = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            $stmt = $pdo->prepare("DELETE FROM users WHERE id=? AND role='user'");
            $stmt->execute([$targetId]);
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException('Akun tidak terhapus atau sudah berubah.');
            }
            $pdo->commit();
            delete_profile_avatar($targetUser['avatar'] ?? null);
            foreach ($evidencePaths as $evidencePath) {
                delete_lesson_evidence(is_string($evidencePath) ? $evidencePath : null);
            }
            flash('success', 'Akun siswa beserta riwayat belajarnya berhasil dihapus permanen.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\Logger::error('Penghapusan akun siswa gagal', [
                'user_id' => $targetId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', 'Akun belum berhasil dihapus. Periksa log aplikasi lalu coba lagi.');
        }
        redirect($returnPage, $returnParams);
    } elseif ($action === 'admin_set_course_visibility') {
        require_admin();
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT) ?: 0;
        $isActive = filter_var($_POST['is_active'] ?? null, FILTER_VALIDATE_INT);
        if (!$courseId || !in_array($isActive, [0, 1], true)) {
            flash('error', 'Kursus atau pengaturan visibilitas tidak valid.');
        } else {
            $stmt = $pdo->prepare('UPDATE courses SET is_active=? WHERE id=?');
            $stmt->execute([$isActive, $courseId]);
            $exists = $pdo->prepare('SELECT id FROM courses WHERE id=?');
            $exists->execute([$courseId]);
            $courseExists = (bool)$exists->fetchColumn();
            flash($courseExists ? 'success' : 'error', $courseExists
                ? ($isActive ? 'Kursus berhasil ditampilkan kepada pengguna.' : 'Kursus disembunyikan dari pengguna.')
                : 'Kursus tidak ditemukan.');
        }
        redirect('admin');
    } elseif ($action === 'sub_save_defaults') {
        $superUser = require_login();
        if (($superUser['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        ensure_subscription_tables($pdo);
        $subTrial = filter_input(INPUT_POST, 'trial_days', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
        $subMonthly = filter_input(INPUT_POST, 'price_monthly', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $subSemester = filter_input(INPUT_POST, 'price_semester', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $subYearly = filter_input(INPUT_POST, 'price_yearly', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_int($subTrial) || !is_int($subMonthly) || !is_int($subSemester) || !is_int($subYearly)) {
            flash('error', 'Pengaturan tidak valid. Periksa kembali angka yang dimasukkan.');
        } else {
            sub_save_setting($pdo, 'trial_days', $subTrial);
            sub_save_setting($pdo, 'price_monthly', $subMonthly);
            sub_save_setting($pdo, 'price_semester', $subSemester);
            sub_save_setting($pdo, 'price_yearly', $subYearly);
            flash('success', 'Pengaturan masa coba dan harga berhasil disimpan.');
        }
        redirect('admin');
    } elseif ($action === 'sub_school_update') {
        $superUser = require_login();
        if (($superUser['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        ensure_subscription_tables($pdo);
        $subSchoolId = filter_input(INPUT_POST, 'school_id', FILTER_VALIDATE_INT) ?: 0;
        $subMode = (string)($_POST['mode'] ?? '');
        $schoolCheck = $pdo->prepare('SELECT name FROM schools WHERE id=?');
        $schoolCheck->execute([$subSchoolId]);
        $subSchoolName = $schoolCheck->fetchColumn();
        if (!$subSchoolId || $subSchoolName === false) {
            flash('error', 'Sekolah tidak ditemukan.');
        } elseif ($subMode === 'trial') {
            $subDays = filter_input(INPUT_POST, 'trial_days', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            if (!is_int($subDays)) {
                flash('error', 'Jumlah hari masa coba tidak valid.');
            } else {
                sub_get_school($pdo, $subSchoolId);
                $pdo->prepare('UPDATE school_subscriptions SET plan=NULL, ends_at=DATE_ADD(NOW(), INTERVAL ' . (int)$subDays . ' DAY), last_due_notice_on=NULL WHERE school_id=?')
                    ->execute([$subSchoolId]);
                sub_log($pdo, $subSchoolId, 'trial', 'Masa coba diatur ' . $subDays . ' hari', (int)$superUser['id']);
                flash('success', 'Masa coba ' . $subSchoolName . ' diatur menjadi ' . $subDays . ' hari.');
            }
        } elseif (isset(SUB_PLAN_MONTHS[$subMode])) {
            $subCurrent = sub_get_school($pdo, $subSchoolId);
            $subBase = max(time(), $subCurrent['ends_ts']);
            $subMonths = SUB_PLAN_MONTHS[$subMode];
            $subNewEnds = date('Y-m-d H:i:s', strtotime('+' . $subMonths . ' months', $subBase));
            $pdo->prepare('UPDATE school_subscriptions SET plan=?, ends_at=?, last_due_notice_on=NULL WHERE school_id=?')
                ->execute([$subMode, $subNewEnds, $subSchoolId]);
            sub_log($pdo, $subSchoolId, 'plan', 'Paket ' . SUB_PLAN_LABELS[$subMode] . ' sampai ' . $subNewEnds, (int)$superUser['id']);
            flash('success', 'Langganan ' . $subSchoolName . ' diperbarui hingga ' . date('d M Y', strtotime($subNewEnds)) . '.');
        } else {
            flash('error', 'Aksi langganan tidak dikenal.');
        }
        redirect('admin');
    } elseif ($action === 'sub_save_payment') {
        $superUser = require_login();
        if (($superUser['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        ensure_subscription_tables($pdo);
        $payBank = trim((string)($_POST['bank_name'] ?? ''));
        $payNumber = trim((string)($_POST['account_number'] ?? ''));
        $payName = trim((string)($_POST['account_name'] ?? ''));
        if (mb_strlen($payBank) > 60 || mb_strlen($payName) > 120 || mb_strlen($payNumber) > 40 || !preg_match('/^[0-9 \-]*$/', $payNumber)) {
            flash('error', 'Data pembayaran tidak valid. Nomor rekening hanya boleh berisi angka, spasi, dan tanda hubung.');
            redirect('admin');
        }
        sub_save_text_setting($pdo, 'payment_bank', $payBank);
        sub_save_text_setting($pdo, 'payment_account_number', $payNumber);
        sub_save_text_setting($pdo, 'payment_account_name', $payName);
        if (!empty($_POST['remove_qr'])) {
            sub_save_text_setting($pdo, 'payment_qr', '');
        }
        $qrFile = $_FILES['payment_qr'] ?? null;
        if ($qrFile && ($qrFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $qrTypes = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
            $qrInfo = ($qrFile['error'] === UPLOAD_ERR_OK && is_uploaded_file($qrFile['tmp_name'])) ? @getimagesize($qrFile['tmp_name']) : false;
            if ($qrFile['error'] !== UPLOAD_ERR_OK || $qrFile['size'] > 2 * 1024 * 1024 || !$qrInfo || !isset($qrTypes[$qrInfo[2]])) {
                flash('error', 'Barcode harus berupa gambar PNG, JPG, atau WEBP dengan ukuran maksimal 2 MB.');
                redirect('admin');
            }
            $qrDir = __DIR__ . '/assets/uploads/payment';
            if (!is_dir($qrDir)) {
                mkdir($qrDir, 0775, true);
            }
            $qrName = 'qr-' . bin2hex(random_bytes(8)) . '.' . $qrTypes[$qrInfo[2]];
            if (move_uploaded_file($qrFile['tmp_name'], $qrDir . '/' . $qrName)) {
                sub_save_text_setting($pdo, 'payment_qr', 'assets/uploads/payment/' . $qrName);
            }
        }
        flash('success', 'Informasi pembayaran berhasil disimpan.');
        redirect('admin');
    } elseif ($action === 'sub_hide_proof' || $action === 'sub_hide_all_proofs') {
        $schoolAdmin = require_login();
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        ensure_subscription_tables($pdo);
        $hideSchoolStmt = $pdo->prepare('SELECT school_id FROM users WHERE id=?');
        $hideSchoolStmt->execute([(int)$schoolAdmin['id']]);
        $hideSchoolId = (int)($hideSchoolStmt->fetchColumn() ?: 0);
        if ($hideSchoolId) {
            if ($action === 'sub_hide_proof') {
                $hideId = filter_input(INPUT_POST, 'proof_id', FILTER_VALIDATE_INT) ?: 0;
                $pdo->prepare("UPDATE subscription_payments SET hidden_for_school=1 WHERE id=? AND school_id=? AND status<>'pending'")
                    ->execute([$hideId, $hideSchoolId]);
            } else {
                $pdo->prepare("UPDATE subscription_payments SET hidden_for_school=1 WHERE school_id=? AND status<>'pending'")
                    ->execute([$hideSchoolId]);
            }
        }
        redirect('school-admin');
    } elseif ($action === 'sub_submit_proof') {
        $schoolAdmin = require_login();
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        ensure_subscription_tables($pdo);
        $proofUserStmt = $pdo->prepare('SELECT school_id FROM users WHERE id=?');
        $proofUserStmt->execute([(int)$schoolAdmin['id']]);
        $proofSchoolId = (int)($proofUserStmt->fetchColumn() ?: 0);
        $proofPlan = (string)($_POST['plan'] ?? '');
        $proofMessage = trim((string)($_POST['message'] ?? ''));
        $proofFile = $_FILES['proof'] ?? null;
        if (!$proofSchoolId) {
            flash('error', 'Sekolah Anda tidak ditemukan.');
        } elseif (!isset(SUB_PLAN_MONTHS[$proofPlan])) {
            flash('error', 'Pilih paket terlebih dahulu.');
        } elseif (mb_strlen($proofMessage) > 500) {
            flash('error', 'Pesan maksimal 500 karakter.');
        } elseif (sub_pending_proof($pdo, $proofSchoolId)) {
            flash('error', 'Bukti pembayaran sebelumnya masih menunggu pemeriksaan super admin.');
        } elseif (!$proofFile || ($proofFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || $proofFile['size'] > 4 * 1024 * 1024 || !is_uploaded_file($proofFile['tmp_name'])) {
            flash('error', 'Unggah foto bukti pembayaran (PNG, JPG, atau WEBP, maksimal 4 MB).');
        } else {
            $proofTypes = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];
            $proofInfo = @getimagesize($proofFile['tmp_name']);
            if (!$proofInfo || !isset($proofTypes[$proofInfo[2]])) {
                flash('error', 'Format bukti pembayaran harus PNG, JPG, atau WEBP.');
            } else {
                $proofDir = __DIR__ . '/assets/uploads/proof';
                if (!is_dir($proofDir)) {
                    mkdir($proofDir, 0775, true);
                }
                $proofName = 'proof-' . bin2hex(random_bytes(8)) . '.' . $proofTypes[$proofInfo[2]];
                if (move_uploaded_file($proofFile['tmp_name'], $proofDir . '/' . $proofName)) {
                    $paymentInsert = $pdo->prepare("INSERT INTO subscription_payments (school_id, submitted_by, plan, message, proof_path, status) VALUES (?, ?, ?, ?, ?, 'pending')");
                    $paymentInsert->execute([$proofSchoolId, (int)$schoolAdmin['id'], $proofPlan, $proofMessage !== '' ? $proofMessage : null, 'assets/uploads/proof/' . $proofName]);
                    $paymentId = (int)$pdo->lastInsertId();
                    $schoolNameStmt = $pdo->prepare('SELECT name FROM schools WHERE id=?');
                    $schoolNameStmt->execute([$proofSchoolId]);
                    $schoolNameText = (string)$schoolNameStmt->fetchColumn();
                    $superAdmins = $pdo->query("SELECT id FROM users WHERE role='super_admin' AND status='active'")->fetchAll(\PDO::FETCH_COLUMN);
                    foreach ($superAdmins as $superId) {
                        sub_notify($pdo, (int)$superId, 'Bukti pembayaran baru', $schoolNameText . ' mengirim bukti pembayaran paket ' . SUB_PLAN_LABELS[$proofPlan] . '. Periksa di Panel Super Admin.', 'info');
                    }
                    try {
                        $whatsAppStatus = WhatsAppPaymentNotifier::notifyNewPayment($schoolNameText, SUB_PLAN_LABELS[$proofPlan]);
                        if ($whatsAppStatus === 'sent') {
                            flash('success', 'Bukti pembayaran terkirim. Notifikasi WhatsApp diterima oleh API dan Super Admin akan memeriksanya.');
                        } else {
                            flash('success', 'Bukti pembayaran terkirim dan notifikasi tersedia di panel Super Admin. WhatsApp belum diaktifkan.');
                        }
                    } catch (\RuntimeException $exception) {
                        \App\Core\Logger::error('Notifikasi WhatsApp bukti pembayaran gagal', [
                            'payment_id' => $paymentId,
                            'message' => $exception->getMessage(),
                        ]);
                        flash('success', 'Bukti pembayaran terkirim dan notifikasi tersedia di panel Super Admin, tetapi WhatsApp gagal dikirim. Periksa konfigurasi dan log aplikasi.');
                    }
                } else {
                    flash('error', 'Bukti pembayaran gagal disimpan. Silakan coba lagi.');
                }
            }
        }
        redirect('school-admin');
    } elseif ($action === 'sub_review_proof') {
        $superUser = require_login();
        if (($superUser['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        ensure_subscription_tables($pdo);
        $reviewId = filter_input(INPUT_POST, 'proof_id', FILTER_VALIDATE_INT) ?: 0;
        $reviewDecision = (string)($_POST['decision'] ?? '');
        $reviewNote = trim((string)($_POST['review_note'] ?? ''));
        $reviewNote = $reviewNote !== '' ? mb_substr($reviewNote, 0, 255) : null;
        $proofStmt = $pdo->prepare('SELECT id, school_id, plan, status FROM subscription_payments WHERE id=?');
        $proofStmt->execute([$reviewId]);
        $proofRow = $proofStmt->fetch();
        if (!$proofRow || $proofRow['status'] !== 'pending') {
            flash('error', 'Bukti pembayaran tidak ditemukan atau sudah diperiksa.');
        } else {
            $schoolAdminStmt = $pdo->prepare("SELECT id FROM users WHERE school_id=? AND role='school_admin' AND status='active' ORDER BY id ASC LIMIT 1");
            $schoolAdminStmt->execute([(int)$proofRow['school_id']]);
            $notifyAdminId = (int)($schoolAdminStmt->fetchColumn() ?: 0);
            if ($reviewDecision === 'approve') {
                $newEnds = sub_extend($pdo, (int)$proofRow['school_id'], (string)$proofRow['plan'], (int)$superUser['id'], 'payment_approved');
                $pdo->prepare("UPDATE subscription_payments SET status='approved', reviewed_by=?, reviewed_at=NOW(), review_note=? WHERE id=?")
                    ->execute([(int)$superUser['id'], $reviewNote, $reviewId]);
                if ($notifyAdminId) {
                    sub_notify($pdo, $notifyAdminId, 'Pembayaran disetujui', 'Bukti pembayaran paket ' . SUB_PLAN_LABELS[$proofRow['plan']] . ' disetujui. Langganan berlaku sampai ' . date('d M Y', strtotime($newEnds)) . '.', 'success');
                }
                flash('success', 'Bukti pembayaran disetujui dan langganan diperpanjang.');
            } elseif ($reviewDecision === 'reject') {
                $pdo->prepare("UPDATE subscription_payments SET status='rejected', reviewed_by=?, reviewed_at=NOW(), review_note=? WHERE id=?")
                    ->execute([(int)$superUser['id'], $reviewNote, $reviewId]);
                if ($notifyAdminId) {
                    sub_notify($pdo, $notifyAdminId, 'Bukti pembayaran belum dapat diterima', 'Silakan kirim ulang bukti pembayaran yang jelas.' . ($reviewNote ? ' Catatan: ' . $reviewNote : ''), 'warning');
                }
                flash('success', 'Bukti pembayaran ditolak.');
            } else {
                flash('error', 'Keputusan tidak dikenal.');
            }
        }
        redirect('admin');
    } elseif ($action === 'school_unlock_all_courses' || $action === 'school_lock_all_courses') {
        $schoolAdmin = require_login();
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        $schoolStmt = $pdo->prepare("SELECT school_id FROM users WHERE id=? AND role='school_admin' AND status='active'");
        $schoolStmt->execute([$schoolAdmin['id']]);
        $unlockSchoolId = (int)($schoolStmt->fetchColumn() ?: 0);
        if (!ensure_school_course_unlocks_table($pdo)) {
            flash('error', 'Fitur buka kunci modul belum dapat diaktifkan. Periksa hak akses database atau jalankan database/migrate_school_course_unlocks.sql.');
        } elseif (!$unlockSchoolId) {
            flash('error', 'Sekolah tidak ditemukan.');
        } elseif ($action === 'school_lock_all_courses') {
            $pdo->prepare('DELETE FROM school_course_unlocks WHERE school_id=?')->execute([$unlockSchoolId]);
            flash('success', 'Modul kembali mengikuti urutan prasyarat untuk siswa di sekolah Anda.');
        } else {
            $insertUnlock = $pdo->prepare('INSERT IGNORE INTO school_course_unlocks (school_id, course_id) VALUES (?, ?)');
            foreach ($pdo->query('SELECT id, slug FROM courses')->fetchAll() as $unlockCourse) {
                if (course_prerequisite((string)$unlockCourse['slug']) !== null) {
                    $insertUnlock->execute([$unlockSchoolId, (int)$unlockCourse['id']]);
                }
            }
            flash('success', 'Semua modul yang terkunci sudah dibuka. Siswa di sekolah Anda sekarang dapat memilih modul yang ingin dipelajari.');
        }
        redirect('school-admin');
    } elseif ($action === 'school_set_course_visibility') {
        $schoolAdmin = require_login();
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT) ?: 0;
        $isVisible = filter_var($_POST['is_visible'] ?? null, FILTER_VALIDATE_INT);
        if (!$schoolCourseVisibilitySchemaReady) {
            flash('error', 'Pengaturan kursus sekolah belum aktif. Jalankan database/migrate_school_course_visibility.sql terlebih dahulu.');
        } elseif (!$courseId || !in_array($isVisible, [0, 1], true)) {
            flash('error', 'Kursus atau pengaturan tampilan tidak valid.');
        } else {
            $schoolStmt = $pdo->prepare("SELECT school_id FROM users WHERE id=? AND role='school_admin' AND status='active'");
            $schoolStmt->execute([$schoolAdmin['id']]);
            $schoolId = $schoolStmt->fetchColumn();
            $courseStmt = $pdo->prepare('SELECT id, is_active FROM courses WHERE id=?');
            $courseStmt->execute([$courseId]);
            $course = $courseStmt->fetch();
            if (!$schoolId || !$course) {
                flash('error', 'Sekolah atau kursus tidak ditemukan.');
            } elseif (!(bool)$course['is_active'] && $isVisible === 1) {
                flash('error', 'Kursus ini dinonaktifkan oleh Super Admin dan belum dapat ditampilkan.');
            } else {
                $stmt = $pdo->prepare('INSERT INTO school_course_visibility (school_id, course_id, is_visible) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE is_visible=VALUES(is_visible)');
                $stmt->execute([(int)$schoolId, $courseId, $isVisible]);
                flash('success', $isVisible
                    ? 'Kursus ditampilkan kepada siswa di sekolah Anda.'
                    : 'Kursus disembunyikan dari siswa di sekolah Anda.');
            }
        }
        redirect('school-admin');
    } elseif ($action === 'school_promote_students') {
        $schoolAdmin = require_login();
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        if (!$schoolClassSchemaReady || !$studentGradeSchemaReady || !$schoolStudentPromotionSchemaReady) {
            flash('error', 'Fitur kenaikan kelas belum aktif. Pastikan migrasi sekolah, kelas, dan tingkat siswa sudah dijalankan sebelum database/migrate_school_promotions.sql.');
            redirect('school-admin');
        }
        $academicYear = trim((string)($_POST['academic_year'] ?? ''));
        if (!preg_match('/\A([0-9]{4})\/([0-9]{4})\z/', $academicYear, $academicYearParts)
            || (int)$academicYearParts[2] !== (int)$academicYearParts[1] + 1) {
            flash('error', 'Tahun ajaran harus berurutan, misalnya 2026/2027.');
            redirect('school-admin');
        }
        $schoolStmt = $pdo->prepare("SELECT s.id FROM schools s JOIN users u ON u.school_id=s.id WHERE u.id=? AND u.role='school_admin' AND u.status='active' AND s.status='active' LIMIT 1");
        $schoolStmt->execute([$schoolAdmin['id']]);
        $schoolId = (int)($schoolStmt->fetchColumn() ?: 0);
        if (!$schoolId) {
            flash('error', 'Sekolah tidak ditemukan atau sedang dinonaktifkan.');
            redirect('school-admin');
        }
        try {
            $pdo->beginTransaction();
            $incompleteStudentsStmt = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE u.school_id=? AND u.role='user' AND u.school_student_status='enrolled' AND (u.class_id IS NULL OR u.grade_level IS NULL OR NOT EXISTS (SELECT 1 FROM school_classes c WHERE c.id=u.class_id AND c.school_id=u.school_id))");
            $incompleteStudentsStmt->execute([$schoolId]);
            $incompleteStudentCount = (int)$incompleteStudentsStmt->fetchColumn();
            if ($incompleteStudentCount > 0) {
                $pdo->rollBack();
                flash('error', sprintf(
                    'Ada %d akun siswa yang belum memiliki kelas dan tingkat yang valid. Lengkapi data wajib terlebih dahulu; kenaikan kelas dibatalkan.',
                    $incompleteStudentCount
                ));
                redirect('school-admin');
            }
            $runStmt = $pdo->prepare('INSERT INTO school_grade_promotions (school_id, academic_year, promoted_by) VALUES (?, ?, ?)');
            $runStmt->execute([$schoolId, $academicYear, (int)$schoolAdmin['id']]);

            $studentsStmt = $pdo->prepare("SELECT id, class_id, grade_level FROM users WHERE school_id=? AND role='user' AND school_student_status='enrolled' AND grade_level IN ('X','XI','XII') ORDER BY id FOR UPDATE");
            $studentsStmt->execute([$schoolId]);
            $students = $studentsStmt->fetchAll();
            if (!$students) {
                $pdo->rollBack();
                flash('error', 'Tidak ada siswa dengan tingkat X, XI, atau XII yang dapat dinaikkan.');
                redirect('school-admin');
            }

            $gradeCounts = ['X' => 0, 'XI' => 0, 'XII' => 0];
            $historyStmt = $pdo->prepare('INSERT INTO school_student_grade_history (school_id, user_id, class_id, grade_level, academic_year) VALUES (?, ?, ?, ?, ?)');
            foreach ($students as $student) {
                $grade = (string)$student['grade_level'];
                $gradeCounts[$grade]++;
                $historyStmt->execute([
                    $schoolId,
                    (int)$student['id'],
                    $student['class_id'] !== null ? (int)$student['class_id'] : null,
                    $grade,
                    $academicYear,
                ]);
            }

            $graduateStmt = $pdo->prepare("UPDATE users SET school_student_status='graduated', grade_level=NULL, class_id=NULL WHERE school_id=? AND role='user' AND school_student_status='enrolled' AND grade_level='XII'");
            $graduateStmt->execute([$schoolId]);
            if ($graduateStmt->rowCount() !== $gradeCounts['XII']) {
                throw new \RuntimeException('Jumlah siswa kelas XII berubah saat proses kenaikan kelas.');
            }
            $xiStmt = $pdo->prepare("UPDATE users SET grade_level='XII' WHERE school_id=? AND role='user' AND school_student_status='enrolled' AND grade_level='XI'");
            $xiStmt->execute([$schoolId]);
            if ($xiStmt->rowCount() !== $gradeCounts['XI']) {
                throw new \RuntimeException('Jumlah siswa kelas XI berubah saat proses kenaikan kelas.');
            }
            $xStmt = $pdo->prepare("UPDATE users SET grade_level='XI' WHERE school_id=? AND role='user' AND school_student_status='enrolled' AND grade_level='X'");
            $xStmt->execute([$schoolId]);
            if ($xStmt->rowCount() !== $gradeCounts['X']) {
                throw new \RuntimeException('Jumlah siswa kelas X berubah saat proses kenaikan kelas.');
            }
            $pdo->prepare('UPDATE school_grade_promotions SET x_promoted_count=?, xi_promoted_count=?, xii_graduated_count=? WHERE school_id=? AND academic_year=?')
                ->execute([$gradeCounts['X'], $gradeCounts['XI'], $gradeCounts['XII'], $schoolId, $academicYear]);
            $pdo->commit();
            flash('success', sprintf(
                'Kenaikan tahun ajaran %s berhasil. %d siswa naik ke XI, %d naik ke XII, dan %d ditandai sebagai alumni. Akun serta progres belajar tetap tersimpan.',
                $academicYear,
                $gradeCounts['X'],
                $gradeCounts['XI'],
                $gradeCounts['XII']
            ));
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $alreadyProcessed = false;
            if ($exception instanceof \PDOException && $exception->getCode() === '23000') {
                $existingRunStmt = $pdo->prepare('SELECT id FROM school_grade_promotions WHERE school_id=? AND academic_year=? LIMIT 1');
                $existingRunStmt->execute([$schoolId, $academicYear]);
                $alreadyProcessed = (bool)$existingRunStmt->fetchColumn();
            }
            if ($alreadyProcessed) {
                flash('error', 'Kenaikan untuk tahun ajaran tersebut sudah pernah diproses. Setiap tahun ajaran hanya dapat diproses satu kali.');
            } else {
                \App\Core\Logger::error('Kenaikan kelas massal gagal', [
                    'school_id' => $schoolId,
                    'academic_year' => $academicYear,
                    'message' => $exception->getMessage(),
                ]);
                flash('error', 'Kenaikan kelas gagal dan tidak ada perubahan yang disimpan. Periksa log aplikasi lalu coba lagi.');
            }
        }
        redirect('school-admin');
    } elseif ($action === 'create_school_class') {
        $schoolAdmin = require_login();
        if (ensure_subscription_tables($pdo) && !sub_user_school_open($pdo, (int)$schoolAdmin['id'])) {
            flash('error', 'Masa langganan sekolah sudah berakhir. Perpanjang langganan untuk menambah kelas.');
            redirect('school-admin');
        }
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        if (!$schoolClassSchemaReady) {
            flash('error', 'Database kelas belum siap. Jalankan database/migrate_school_classes.sql terlebih dahulu.');
            redirect('school-admin');
        }
        $className = trim((string)($_POST['class_name'] ?? ''));
        if (mb_strlen($className) < 2 || mb_strlen($className) > 80) {
            flash('error', 'Nama kelas harus terdiri dari 2–80 karakter.');
            redirect('school-admin');
        }
        $schoolStmt = $pdo->prepare("SELECT s.id FROM schools s JOIN users u ON u.school_id=s.id WHERE u.id=? AND u.role='school_admin' AND u.status='active' AND s.status='active' LIMIT 1");
        $schoolStmt->execute([$schoolAdmin['id']]);
        $schoolId = $schoolStmt->fetchColumn();
        if (!$schoolId) {
            flash('error', 'Sekolah tidak ditemukan atau sedang dinonaktifkan.');
            redirect('school-admin');
        }
        try {
            $stmt = $pdo->prepare("INSERT INTO school_classes (school_id, name, status) VALUES (?, ?, 'active')");
            $stmt->execute([(int)$schoolId, $className]);
            flash('success', 'Kelas berhasil ditambahkan.');
        } catch (Throwable $exception) {
            \App\Core\Logger::error('Pembuatan kelas sekolah gagal', [
                'school_id' => (int)$schoolId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', $exception instanceof \PDOException && $exception->getCode() === '23000'
                ? 'Nama kelas tersebut sudah digunakan di sekolah ini.'
                : 'Kelas belum berhasil ditambahkan. Periksa log aplikasi lalu coba lagi.');
        }
        redirect('school-admin');
    } elseif ($action === 'toggle_school_class_status') {
        $schoolAdmin = require_login();
        if (($schoolAdmin['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Admin Sekolah.');
        }
        $classId = filter_var($_POST['class_id'] ?? '', FILTER_VALIDATE_INT);
        if (!$schoolClassSchemaReady || !$classId || $classId < 1) {
            flash('error', !$schoolClassSchemaReady
                ? 'Database kelas belum siap. Jalankan database/migrate_school_classes.sql terlebih dahulu.'
                : 'Kelas yang dipilih tidak valid.');
            redirect('school-admin');
        }
        $stmt = $pdo->prepare("UPDATE school_classes c JOIN users u ON u.school_id=c.school_id SET c.status=IF(c.status='active','suspended','active') WHERE c.id=? AND u.id=? AND u.role='school_admin' AND u.status='active'");
        $stmt->execute([$classId, $schoolAdmin['id']]);
        flash($stmt->rowCount() ? 'success' : 'error', $stmt->rowCount()
            ? 'Status kelas berhasil diperbarui.'
            : 'Kelas tidak ditemukan atau statusnya tidak berubah.');
        redirect('school-admin');
    } elseif ($action === 'edit_school_name') {
        $superAdmin = require_login();
        if (($superAdmin['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        if (!school_admin_schema_ready($pdo)) {
            flash('error', 'Database sekolah belum siap. Jalankan database/migrate_school_admins.sql terlebih dahulu.');
            redirect('school-admins');
        }
        $schoolId = filter_var($_POST['school_id'] ?? '', FILTER_VALIDATE_INT);
        $schoolName = trim((string)($_POST['school_name'] ?? ''));
        if (!$schoolId || $schoolId < 1 || mb_strlen($schoolName) < 2 || mb_strlen($schoolName) > 160) {
            flash('error', 'Nama atau data sekolah tidak valid. Nama sekolah harus terdiri dari 2–160 karakter.');
            redirect('school-admins');
        }
        $duplicateCheck = $pdo->prepare('SELECT id FROM schools WHERE name=? AND id<>? LIMIT 1');
        $duplicateCheck->execute([$schoolName, $schoolId]);
        if ($duplicateCheck->fetchColumn()) {
            flash('error', 'Nama sekolah tersebut sudah digunakan. Gunakan nama yang berbeda agar siswa tidak salah memilih.');
            redirect('school-admins');
        }
        $schoolCheck = $pdo->prepare('SELECT name FROM schools WHERE id=?');
        $schoolCheck->execute([$schoolId]);
        $oldSchoolName = $schoolCheck->fetchColumn();
        if ($oldSchoolName === false) {
            flash('error', 'Sekolah tidak ditemukan.');
            redirect('school-admins');
        }
        if ($oldSchoolName === $schoolName) {
            flash('success', 'Nama sekolah tidak berubah.');
            redirect('school-admins');
        }
        $stmt = $pdo->prepare('UPDATE schools SET name=? WHERE id=?');
        $stmt->execute([$schoolName, $schoolId]);
        flash('success', 'Nama sekolah berhasil diperbarui. Daftar pendaftaran akan mengikuti nama terbaru secara otomatis.');
        redirect('school-admins');
    } elseif ($action === 'create_school_admin') {
        $superAdmin = require_login();
        if (($superAdmin['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        $schoolName = trim((string)($_POST['school_name'] ?? ''));
        $schoolIdInput = trim((string)($_POST['school_id'] ?? ''));
        $schoolId = $schoolIdInput === '' ? null : filter_var($schoolIdInput, FILTER_VALIDATE_INT);
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $username = trim((string)($_POST['username'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $initialPassword = (string)($_POST['initial_password'] ?? '');
        if ($schoolIdInput !== '' && ($schoolId === false || $schoolId < 1)) $errors[] = 'Sekolah yang dipilih tidak valid.';
        if ($schoolId !== false && $schoolId !== null && $schoolName !== '') $errors[] = 'Pilih sekolah yang sudah ada atau isi nama sekolah baru, jangan keduanya.';
        if ($schoolId === false || $schoolId === null) {
            if (mb_strlen($schoolName) < 2 || mb_strlen($schoolName) > 160) $errors[] = 'Nama sekolah baru harus terdiri dari 2–160 karakter.';
        }
        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) $errors[] = 'Nama admin harus terdiri dari 2–120 karakter.';
        if (!preg_match('/^[a-zA-Z0-9_]{3,40}$/', $username)) $errors[] = 'Username harus 3–40 karakter, hanya huruf, angka, dan garis bawah.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email admin tidak valid.';
        if (strlen($initialPassword) < 12) $errors[] = 'Password awal minimal 12 karakter.';
        if (!school_admin_schema_ready($pdo)) $errors[] = 'Database belum siap. Jalankan database/migrate_school_admins.sql terlebih dahulu.';

        if (!$errors) {
            if ($schoolId !== false && $schoolId !== null) {
                $schoolCheck = $pdo->prepare('SELECT id FROM schools WHERE id=?');
                $schoolCheck->execute([$schoolId]);
                if (!$schoolCheck->fetchColumn()) $errors[] = 'Sekolah yang dipilih tidak ditemukan.';
            }
            $check = $pdo->prepare('SELECT id FROM users WHERE username=? OR email=? LIMIT 1');
            if (!$errors) $check->execute([$username, $email]);
            if (!$errors && $check->fetch()) {
                $errors[] = 'Username atau email sudah digunakan akun lain.';
            } elseif (!$errors) {
                try {
                    $pdo->beginTransaction();
                    if ($schoolId === false || $schoolId === null) {
                        $stmt = $pdo->prepare("INSERT INTO schools (name, status) VALUES (?, 'active')");
                        $stmt->execute([$schoolName]);
                        $schoolId = (int)$pdo->lastInsertId();
                    }
                    $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, password_hash, role, must_change_password, school_id, status) VALUES (?, ?, ?, ?, 'school_admin', 1, ?, 'active')");
                    $stmt->execute([$fullName, $username, $email, password_hash($initialPassword, PASSWORD_DEFAULT), $schoolId]);
                    $pdo->commit();
                    flash('success', 'Akun admin sekolah berhasil dibuat. Sampaikan password awal secara pribadi; admin wajib menggantinya saat login pertama.');
                    redirect('school-admins');
                } catch (Throwable $exception) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    \App\Core\Logger::error('Pembuatan sekolah/admin sekolah gagal', [
                        'username' => $username,
                        'message' => $exception->getMessage(),
                    ]);
                    $errors[] = $exception instanceof \PDOException && $exception->getCode() === '23000'
                        ? 'Username atau email baru saja dipakai. Muat ulang dan gunakan identitas lain.'
                        : 'Sekolah dan akun admin belum berhasil dibuat. Periksa log aplikasi lalu coba lagi.';
                }
            }
        }
        $page = 'school-admins';
    } elseif ($action === 'edit_school_admin') {
        $superAdmin = require_login();
        if (($superAdmin['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }

        if (!school_admin_schema_ready($pdo)) $errors[] = 'Database belum siap. Jalankan database/migrate_school_admins.sql terlebih dahulu.';
        $accountId = filter_var($_POST['user_id'] ?? '', FILTER_VALIDATE_INT);
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $username = trim((string)($_POST['username'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $newPassword = (string)($_POST['new_password'] ?? '');
        $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
        if (!$accountId || $accountId < 1) $errors[] = 'Akun admin yang dipilih tidak valid.';
        if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 120) $errors[] = 'Nama admin harus terdiri dari 2–120 karakter.';
        if (!preg_match('/^[a-zA-Z0-9_]{3,40}$/', $username)) $errors[] = 'Username harus 3–40 karakter, hanya huruf, angka, dan garis bawah.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email admin tidak valid.';
        if ($newPassword !== '' && strlen($newPassword) < 12) $errors[] = 'Password baru minimal 12 karakter.';
        if ($newPassword !== $passwordConfirm) $errors[] = 'Konfirmasi password baru tidak sama.';

        if (!$errors) {
            $accountCheck = $pdo->prepare("SELECT id FROM users WHERE id=? AND role='school_admin'");
            $accountCheck->execute([$accountId]);
            if (!$accountCheck->fetchColumn()) {
                $errors[] = 'Akun admin sekolah tidak ditemukan.';
            }
        }
        if (!$errors) {
            $identityCheck = $pdo->prepare('SELECT id FROM users WHERE (username=? OR email=?) AND id<>? LIMIT 1');
            $identityCheck->execute([$username, $email, $accountId]);
            if ($identityCheck->fetch()) $errors[] = 'Username atau email sudah digunakan akun lain.';
        }
        if (!$errors) {
            try {
                if ($newPassword !== '') {
                    $stmt = $pdo->prepare("UPDATE users SET full_name=?, username=?, email=?, password_hash=?, must_change_password=1 WHERE id=? AND role='school_admin'");
                    $stmt->execute([$fullName, $username, $email, password_hash($newPassword, PASSWORD_DEFAULT), $accountId]);
                } else {
                    $stmt = $pdo->prepare("UPDATE users SET full_name=?, username=?, email=? WHERE id=? AND role='school_admin'");
                    $stmt->execute([$fullName, $username, $email, $accountId]);
                }
                flash('success', 'Data akun admin sekolah berhasil diperbarui.' . ($newPassword !== '' ? ' Sampaikan password sementara secara pribadi; admin wajib menggantinya saat login berikutnya.' : ''));
                redirect('school-admins');
            } catch (Throwable $exception) {
                \App\Core\Logger::error('Perubahan akun admin sekolah gagal', [
                    'user_id' => $accountId,
                    'message' => $exception->getMessage(),
                ]);
                $errors[] = $exception instanceof \PDOException && $exception->getCode() === '23000'
                    ? 'Username atau email baru saja dipakai. Gunakan identitas lain.'
                    : 'Data akun admin belum berhasil diperbarui. Periksa log aplikasi lalu coba lagi.';
            }
        }
        $page = 'school-admins';
    } elseif ($action === 'set_school_admin_status') {
        $superAdmin = require_login();
        if (($superAdmin['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }

        $accountId = filter_var($_POST['user_id'] ?? '', FILTER_VALIDATE_INT);
        $status = (string)($_POST['status'] ?? '');
        if (!school_admin_schema_ready($pdo)) {
            flash('error', 'Database belum siap. Jalankan database/migrate_school_admins.sql terlebih dahulu.');
        } elseif (!$accountId || $accountId < 1 || !in_array($status, ['active', 'suspended'], true)) {
            flash('error', 'Akun atau status yang dipilih tidak valid.');
        } else {
            $stmt = $pdo->prepare("UPDATE users SET status=? WHERE id=? AND role='school_admin'");
            $stmt->execute([$status, $accountId]);
            $updated = $stmt->rowCount() === 1;
            flash($updated ? 'success' : 'error', $updated
                ? 'Status akun admin sekolah berhasil diperbarui.'
                : 'Akun admin sekolah tidak ditemukan atau statusnya tidak berubah.');
        }
        redirect('school-admins');
    } elseif ($action === 'delete_school_account') {
        $superAdmin = require_login();
        if (($superAdmin['role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
        $accountId = filter_var($_POST['user_id'] ?? '', FILTER_VALIDATE_INT);
        if (!school_admin_schema_ready($pdo)) {
            flash('error', 'Database belum siap. Jalankan database/migrate_school_admins.sql terlebih dahulu.');
            redirect('school-admins');
        }
        if (!$accountId || $accountId < 1) {
            flash('error', 'Akun Admin Sekolah yang dipilih tidak valid.');
            redirect('school-admins');
        }
        try {
            $pdo->beginTransaction();
            $schoolStmt = $pdo->prepare("SELECT school_id FROM users WHERE id=? AND role='school_admin' AND school_id IS NOT NULL FOR UPDATE");
            $schoolStmt->execute([$accountId]);
            $schoolId = $schoolStmt->fetchColumn();
            if (!$schoolId) {
                throw new \RuntimeException('Akun Admin Sekolah tidak ditemukan atau tidak terhubung dengan sekolah.');
            }
            $accountStmt = $pdo->prepare("SELECT id, avatar FROM users WHERE school_id=? AND role IN ('school_admin','user') FOR UPDATE");
            $accountStmt->execute([(int)$schoolId]);
            $schoolAccounts = $accountStmt->fetchAll();
            if (!$schoolAccounts) {
                throw new \RuntimeException('Tidak ada akun yang dapat dihapus untuk sekolah ini.');
            }
            $accountIds = array_map(
                static fn(array $account): int => (int)$account['id'],
                $schoolAccounts
            );
            $evidencePaths = [];
            if ($accountIds) {
                $placeholders = implode(',', array_fill(0, count($accountIds), '?'));
                $evidenceStmt = $pdo->prepare("SELECT evidence_image FROM lesson_progress WHERE user_id IN ({$placeholders}) AND evidence_image IS NOT NULL");
                $evidenceStmt->execute($accountIds);
                $evidencePaths = $evidenceStmt->fetchAll(\PDO::FETCH_COLUMN);
            }
            $avatars = array_column($schoolAccounts, 'avatar');
            $deleteAccounts = $pdo->prepare("DELETE FROM users WHERE school_id=? AND role IN ('school_admin','user')");
            $deleteAccounts->execute([(int)$schoolId]);
            if ($deleteAccounts->rowCount() !== count($schoolAccounts)) {
                throw new \RuntimeException('Tidak semua akun sekolah berhasil dihapus.');
            }
            $deleteSchool = $pdo->prepare('DELETE FROM schools WHERE id=?');
            $deleteSchool->execute([(int)$schoolId]);
            if ($deleteSchool->rowCount() !== 1) {
                throw new \RuntimeException('Data sekolah tidak berhasil dihapus.');
            }
            $pdo->commit();
            foreach ($avatars as $avatar) {
                delete_profile_avatar(is_string($avatar) ? $avatar : null);
            }
            foreach ($evidencePaths as $evidencePath) {
                delete_lesson_evidence(is_string($evidencePath) ? $evidencePath : null);
            }
            flash('success', 'Sekolah berhasil dihapus beserta akun Admin Sekolah, akun siswa, kelas, dan riwayat belajar terkait.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\Logger::error('Penghapusan sekolah dan akun terkait gagal', [
                'user_id' => (int)$accountId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', 'Sekolah belum berhasil dihapus. Periksa log aplikasi lalu coba lagi.');
        }
        redirect('school-admins');
    } elseif ($action === 'read_notifications') {
        $user = require_login();
        $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
        $stmt->execute([$user['id']]);
        $returnPage = (string)($_POST['return_page'] ?? 'dashboard');
        if (!in_array($returnPage, ['dashboard', 'courses', 'profile', 'learn', 'ai-tutor'], true)) $returnPage = 'dashboard';
        $params = [];
        if (in_array($returnPage, ['learn', 'ai-tutor'], true)) {
            $courseId = filter_var($_POST['course_id'] ?? null, FILTER_VALIDATE_INT);
            if ($courseId) $params['course_id'] = $courseId;
        }
        redirect($returnPage, $params);
    } elseif ($action === 'learning_heartbeat') {
        $user = require_login();
        if (!learning_activity_schema_ready($pdo)) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Fitur pemantauan aktivitas belum aktif. Jalankan database/migrate_learning_activity.sql.']);
            exit;
        }
        $courseId = filter_var($_POST['course_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $lessonId = filter_var($_POST['lesson_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        if (!$courseId || !$lessonId) {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Kursus atau materi tidak valid.']);
            exit;
        }
        $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
        $accessCheck = $pdo->prepare("SELECT c.id FROM courses c JOIN enrollments e ON e.course_id=c.id WHERE c.id=? AND c.is_active=1 AND e.user_id=? AND e.status='active'{$visibilityClause}");
        $accessCheck->execute($schoolCourseVisibilitySchemaReady ? [$courseId, $user['id'], $user['id']] : [$courseId, $user['id']]);
        if (!$accessCheck->fetch()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Kursus tidak tersedia untuk akun Anda.']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE enrollments e JOIN lessons l ON l.id=? JOIN modules m ON m.id=l.module_id SET e.last_lesson_id=l.id, e.last_activity_at=NOW() WHERE e.user_id=? AND e.course_id=? AND e.course_id=m.course_id AND e.status='active' AND l.is_active=1 AND m.is_active=1");
        $stmt->execute([$lessonId, $user['id'], $courseId]);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['tracked' => $stmt->rowCount() > 0]);
        exit;
    } elseif ($action === 'stream_course_ai') {
        $user = require_login();
        if (ensure_subscription_tables($pdo) && ($user['role'] ?? '') === 'user' && !sub_user_school_open($pdo, (int)$user['id'])) {
            send_tutor_stream_error(403, 'Langganan sekolah sudah berakhir. AI Tutor sementara dikunci.');
        }
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT) ?: 0;
        $question = trim((string)($_POST['question'] ?? ''));
        if ($courseId < 1 || $question === '' || mb_strlen($question) > 1200) {
            send_tutor_stream_error(422, 'Pilih kursus dan tulis pertanyaan maksimal 1.200 karakter.');
        }

        $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
        $stmt = $pdo->prepare("SELECT c.id FROM courses c JOIN enrollments e ON e.course_id=c.id WHERE c.id=? AND c.is_active=1 AND e.user_id=?{$visibilityClause}");
        $stmt->execute($schoolCourseVisibilitySchemaReady ? [$courseId, $user['id'], $user['id']] : [$courseId, $user['id']]);
        if (!$stmt->fetch()) {
            send_tutor_stream_error(403, 'Asisten hanya tersedia untuk kursus yang sudah kamu ikuti.');
        }

        $historyKey = $user['id'] . ':' . $courseId;
        $history = $_SESSION['course_tutor'][$historyKey] ?? [];
        $rateKey = (string)$user['id'];
        $recentRequests = array_values(array_filter(
            $_SESSION['course_tutor_rate'][$rateKey] ?? [],
            static fn($timestamp): bool => is_int($timestamp) && $timestamp > time() - 60
        ));
        if (count($recentRequests) >= 8) {
            send_tutor_stream_error(429, 'Batas pertanyaan sementara tercapai. Coba lagi dalam satu menit.');
        }
        $recentRequests[] = time();
        $_SESSION['course_tutor_rate'][$rateKey] = $recentRequests;

        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/x-ndjson; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('X-Accel-Buffering: no');
        ini_set('zlib.output_compression', '0');
        send_tutor_stream_event(['type' => 'start']);

        try {
            $receivedChunks = false;
            $answer = (new CourseTutor())->answer(
                $pdo,
                $courseId,
                $question,
                $history,
                static function (string $chunk) use (&$receivedChunks): void {
                    $receivedChunks = true;
                    send_tutor_stream_event(['type' => 'chunk', 'content' => $chunk]);
                }
            );
            if (!$receivedChunks) {
                send_tutor_stream_event(['type' => 'chunk', 'content' => $answer]);
            }

            $history[] = ['role' => 'user', 'content' => $question];
            $history[] = ['role' => 'assistant', 'content' => $answer];
            $_SESSION['course_tutor'][$historyKey] = array_slice($history, -10);
            session_write_close();
            send_tutor_stream_event(['type' => 'done']);
        } catch (CourseTutorException $exception) {
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            send_tutor_stream_event(['type' => 'error', 'message' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            \App\Core\Logger::error('Tutor kursus gagal menjawab secara streaming', [
                'user_id' => $user['id'],
                'course_id' => $courseId,
                'message' => $exception->getMessage(),
            ]);
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            send_tutor_stream_event(['type' => 'error', 'message' => 'Pertanyaan belum dapat dijawab. Silakan coba lagi.']);
        }
        exit;
    } elseif ($action === 'ask_course_ai') {
        $user = require_login();
        if (ensure_subscription_tables($pdo) && ($user['role'] ?? '') === 'user' && !sub_user_school_open($pdo, (int)$user['id'])) {
            flash('error', 'Langganan sekolah sudah berakhir. AI Tutor sementara dikunci.');
            redirect('ai-tutor');
        }
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT) ?: 0;
        $question = trim((string)($_POST['question'] ?? ''));
        if ($courseId < 1 || $question === '' || mb_strlen($question) > 1200) {
            flash('error', 'Pilih kursus dan tulis pertanyaan maksimal 1.200 karakter.');
            redirect('ai-tutor', $courseId > 0 ? ['course_id' => $courseId] : []);
        }

        $stmt = $pdo->prepare("SELECT c.id FROM courses c JOIN enrollments e ON e.course_id=c.id WHERE c.id=? AND c.is_active=1 AND e.user_id=?");
        $stmt->execute([$courseId, $user['id']]);
        if (!$stmt->fetch()) {
            flash('error', 'Asisten hanya tersedia untuk kursus yang sudah kamu ikuti.');
            redirect('ai-tutor');
        }

        $historyKey = $user['id'] . ':' . $courseId;
        $history = $_SESSION['course_tutor'][$historyKey] ?? [];
        try {
            $rateKey = (string)$user['id'];
            $recentRequests = array_values(array_filter(
                $_SESSION['course_tutor_rate'][$rateKey] ?? [],
                static fn($timestamp): bool => is_int($timestamp) && $timestamp > time() - 60
            ));
            if (count($recentRequests) >= 8) {
                flash('error', 'Batas pertanyaan sementara tercapai. Coba lagi dalam satu menit.');
                redirect_tutor_chat($courseId);
            }

            $answer = (new CourseTutor())->answer($pdo, $courseId, $question, $history);
            $recentRequests[] = time();
            $_SESSION['course_tutor_rate'][$rateKey] = $recentRequests;
            $history[] = ['role' => 'user', 'content' => $question];
            $history[] = ['role' => 'assistant', 'content' => $answer];
            $_SESSION['course_tutor'][$historyKey] = array_slice($history, -10);
        } catch (CourseTutorException $exception) {
            flash('error', $exception->getMessage());
        } catch (Throwable $exception) {
            \App\Core\Logger::error('Tutor kursus gagal menjawab', [
                'user_id' => $user['id'],
                'course_id' => $courseId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', 'Pertanyaan belum dapat dijawab. Silakan coba lagi.');
        }
        redirect_tutor_chat($courseId);
    } elseif ($action === 'clear_course_ai') {
        $user = require_login();
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT) ?: 0;
        if ($courseId > 0) unset($_SESSION['course_tutor'][$user['id'] . ':' . $courseId]);
        redirect('ai-tutor', $courseId > 0 ? ['course_id' => $courseId] : []);
    } elseif ($action === 'register') {
        $name = trim((string)($_POST['full_name'] ?? ''));
        $username = trim((string)($_POST['username'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        $schoolIdInput = trim((string)($_POST['school_id'] ?? ''));
        $schoolId = $schoolIdInput === '' ? null : filter_var($schoolIdInput, FILTER_VALIDATE_INT);
        $classIdInput = trim((string)($_POST['class_id'] ?? ''));
        $classId = $classIdInput === '' ? null : filter_var($classIdInput, FILTER_VALIDATE_INT);
        $gradeLevelInput = trim((string)($_POST['grade_level'] ?? ''));
        $gradeLevel = $gradeLevelInput === '' ? null : $gradeLevelInput;
        if ($schoolId && ensure_subscription_tables($pdo) && !sub_school_open($pdo, (int)$schoolId)) {
            $errors[] = 'Pendaftaran di sekolah ini sedang ditutup karena masa langganan berakhir. Silakan hubungi admin sekolah.';
        }

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors[] = 'Nama harus terdiri dari 2–120 karakter.';
        if (!preg_match('/^[a-zA-Z0-9_]{3,40}$/', $username)) $errors[] = 'Username harus 3–40 karakter, hanya huruf, angka, dan garis bawah.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Format email tidak valid.';
        if (strlen($password) < 8) $errors[] = 'Password minimal 8 karakter.';
        if ($password !== $confirm) $errors[] = 'Konfirmasi password tidak sama.';
        if ($studentGradeSchemaReady && $gradeLevel === null) {
            $errors[] = 'Pilih tingkat kelas X, XI, atau XII sebelum membuat akun.';
        } elseif ($gradeLevel !== null && (!$studentGradeSchemaReady || !in_array($gradeLevel, ['X', 'XI', 'XII'], true))) {
            $errors[] = 'Tingkat kelas tidak valid. Pilih X, XI, atau XII.';
        }
        if ($schoolClassSchemaReady && $schoolId === null) {
            $errors[] = 'Pilih sekolah sebelum membuat akun.';
        } elseif ($schoolIdInput !== '' && (!$schoolClassSchemaReady || $schoolId === false || $schoolId < 1)) {
            $errors[] = 'Sekolah yang dipilih tidak valid. Muat ulang halaman lalu pilih sekolah yang tersedia.';
        }
        if ($schoolClassSchemaReady && $classId === null) {
            $errors[] = 'Pilih rombongan kelas sebelum membuat akun.';
        } elseif ($classIdInput !== '' && (!$schoolClassSchemaReady || $classId === false || $classId < 1)) {
            $errors[] = 'Kelas yang dipilih tidak valid. Muat ulang halaman lalu pilih kelas yang tersedia.';
        }
        if ($schoolClassSchemaReady && $schoolId !== null && !$errors) {
            $schoolStmt = $pdo->prepare("SELECT id FROM schools WHERE id=? AND status='active' AND EXISTS (SELECT 1 FROM school_classes WHERE school_id=schools.id AND status='active') AND EXISTS (SELECT 1 FROM users active_admin WHERE active_admin.school_id=schools.id AND active_admin.role='school_admin' AND active_admin.status='active')");
            $schoolStmt->execute([$schoolId]);
            if (!$schoolStmt->fetchColumn()) $errors[] = 'Sekolah yang dipilih tidak memiliki kelas aktif atau sudah tidak tersedia.';
        }
        if ($classId !== null && !$errors) {
            $classStmt = $pdo->prepare("SELECT c.school_id FROM school_classes c JOIN schools s ON s.id=c.school_id WHERE c.id=? AND c.status='active' AND s.status='active' AND EXISTS (SELECT 1 FROM users active_admin WHERE active_admin.school_id=s.id AND active_admin.role='school_admin' AND active_admin.status='active')");
            $classStmt->execute([$classId]);
            $classSchoolId = $classStmt->fetchColumn();
            if (!$classSchoolId || $schoolId === null || (int)$classSchoolId !== (int)$schoolId) {
                $errors[] = 'Kelas tidak sesuai dengan sekolah yang dipilih. Pilih ulang sekolah dan kelas.';
            }
        } else {
            $classSchoolId = $schoolId;
        }

        if (!$errors) {
            $check = $pdo->prepare('SELECT id FROM users WHERE email = ? OR username = ? LIMIT 1');
            $check->execute([$email, $username]);
            if ($check->fetch()) {
                $errors[] = 'Email atau username sudah digunakan.';
            } else {
                if ($schoolClassSchemaReady && $studentGradeSchemaReady) {
                    $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, password_hash, role, school_id, class_id, grade_level, status) VALUES (?, ?, ?, ?, 'user', ?, ?, ?, 'active')");
                    $stmt->execute([$name, $username, $email, password_hash($password, PASSWORD_DEFAULT), $classSchoolId, $classId, $gradeLevel]);
                } elseif ($schoolClassSchemaReady) {
                    $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, password_hash, role, school_id, class_id, status) VALUES (?, ?, ?, ?, 'user', ?, ?, 'active')");
                    $stmt->execute([$name, $username, $email, password_hash($password, PASSWORD_DEFAULT), $classSchoolId, $classId]);
                } elseif ($studentGradeSchemaReady) {
                    $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, password_hash, role, grade_level, status) VALUES (?, ?, ?, ?, 'user', ?, 'active')");
                    $stmt->execute([$name, $username, $email, password_hash($password, PASSWORD_DEFAULT), $gradeLevel]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO users (full_name, username, email, password_hash, role, status) VALUES (?, ?, ?, ?, 'user', 'active')");
                    $stmt->execute([$name, $username, $email, password_hash($password, PASSWORD_DEFAULT)]);
                }
                flash('success', 'Akun berhasil dibuat. Silakan login.');
                redirect('login');
            }
        }
        $page = 'register';
    } elseif ($action === 'login') {
        unset($_SESSION['login_lockout_key']);
        $identity = trim((string)($_POST['identity'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $lockKey = login_attempt_key($identity);
        $loginLockRemaining = login_lock_remaining($pdo, $lockKey);

        $user = null;
        if ($loginLockRemaining === 0) {
            $stmt = $pdo->prepare("SELECT id, full_name, username, email, password_hash, role, status, avatar, bio, xp, level, must_change_password FROM users WHERE email = ? OR username = ? LIMIT 1");
            $stmt->execute([strtolower($identity), $identity]);
            $user = $stmt->fetch();
        }

        if ($loginLockRemaining > 0) {
            $_SESSION['login_lockout_key'] = $lockKey;
            $page = 'login';
        } elseif (!$user || !password_verify($password, $user['password_hash'])) {
            $loginLockRemaining = login_register_failure($pdo, $lockKey);
            if ($loginLockRemaining > 0) {
                $_SESSION['login_lockout_key'] = $lockKey;
            } else {
                $errors[] = 'Email/username atau password tidak sesuai.';
            }
            $page = 'login';
        } elseif ($user['status'] !== 'active') {
            $errors[] = 'Akun sedang dinonaktifkan. Hubungi administrator.';
            $page = 'login';
        } else {
            session_regenerate_id(true);
            login_clear_attempts($pdo, $lockKey);
            unset($user['password_hash']);
            $levelStmt = $pdo->prepare('UPDATE users SET level=FLOOR(xp / 100) + 1 WHERE id=?');
            $levelStmt->execute([$user['id']]);
            $user['level'] = intdiv((int)$user['xp'], 100) + 1;
            $_SESSION['user'] = $user;
            $upd = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
            $upd->execute([$user['id']]);
            if ((int)$user['must_change_password'] === 1) {
                redirect('change-password');
            }
            redirect(match ($user['role']) {
                'super_admin', 'admin' => 'admin',
                'school_admin' => 'school-admin',
                default => 'dashboard',
            });
        }
    } elseif ($action === 'change_initial_password') {
        $user = require_login();
        if ((int)($user['must_change_password'] ?? 0) !== 1) {
            redirect('dashboard');
        }
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['password_confirm'] ?? '');
        if ($currentPassword === '') {
            $errors[] = 'Masukkan password lama yang masih digunakan saat ini.';
        } else {
            $passwordStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=?');
            $passwordStmt->execute([$user['id']]);
            $passwordHash = $passwordStmt->fetchColumn();
            if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
                $errors[] = 'Password lama yang Anda masukkan tidak sesuai.';
            }
        }
        if (strlen($newPassword) < 12) {
            $errors[] = 'Password baru minimal 12 karakter.';
        } elseif ($newPassword !== $confirmPassword) {
            $errors[] = 'Konfirmasi password baru tidak sama.';
        } elseif (!$errors) {
            $stmt = $pdo->prepare('UPDATE users SET password_hash=?, must_change_password=0 WHERE id=? AND must_change_password=1');
            $stmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), $user['id']]);
            if ($stmt->rowCount() !== 1) {
                flash('error', 'Password belum berhasil diperbarui. Silakan coba lagi.');
                redirect('change-password');
            }
            session_regenerate_id(true);
            $_SESSION['user']['must_change_password'] = 0;
            flash('success', 'Password berhasil diganti.');
            redirect(match ($user['role']) {
                'super_admin', 'admin' => 'admin',
                'school_admin' => 'school-admin',
                default => 'dashboard',
            });
        }
        $page = 'change-password';
    } elseif ($action === 'profile_avatar') {
        $user = require_login();
        $newAvatar = null;
        try {
            $base64 = trim((string)($_POST['avatar_base64'] ?? ''));
            if ($base64 !== '') {
                $newAvatar = store_profile_avatar_base64($base64);
            } else {
                $newAvatar = store_profile_avatar($_FILES['avatar'] ?? []);
            }
            $stmt = $pdo->prepare('UPDATE users SET avatar = ? WHERE id = ?');
            $stmt->execute([$newAvatar, $user['id']]);
        } catch (\RuntimeException $exception) {
            flash('error', $exception->getMessage());
            redirect('profile');
        } catch (Throwable $exception) {
            delete_profile_avatar($newAvatar);
            throw $exception;
        }
        delete_profile_avatar($user['avatar'] ?? null);
        $_SESSION['user']['avatar'] = $newAvatar;
        flash('success', 'Foto profil berhasil diperbarui.');
        redirect('profile');
    } elseif ($action === 'profile') {
        $user = require_login();
        $name = trim((string)($_POST['full_name'] ?? ''));
        $bio = trim((string)($_POST['bio'] ?? ''));
        $currentPassword = (string)($_POST['current_password'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirmPassword = (string)($_POST['password_confirm'] ?? '');
        $hasClassSelection = array_key_exists('class_id', $_POST);
        $classIdInput = $hasClassSelection ? trim((string)$_POST['class_id']) : '';
        $classId = $classIdInput === '' ? null : filter_var($classIdInput, FILTER_VALIDATE_INT);
        $classSchoolId = null;
        $newAvatar = null;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors[] = 'Nama harus terdiri dari 2–120 karakter.';
        if (mb_strlen($bio) > 500) $errors[] = 'Bio maksimal 500 karakter.';
        if ($newPassword !== '') {
            if ($currentPassword === '') {
                $errors[] = 'Masukkan password lama yang masih digunakan saat ini.';
            } else {
                $passwordStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=?');
                $passwordStmt->execute([$user['id']]);
                $passwordHash = $passwordStmt->fetchColumn();
                if (!is_string($passwordHash) || !password_verify($currentPassword, $passwordHash)) {
                    $errors[] = 'Password lama yang Anda masukkan tidak sesuai.';
                }
            }
            if (strlen($newPassword) < 8) $errors[] = 'Password baru minimal 8 karakter.';
            if ($newPassword !== $confirmPassword) $errors[] = 'Konfirmasi password baru tidak sama.';
        }
        if (($user['role'] ?? '') === 'user' && $schoolClassSchemaReady) {
            if (!$hasClassSelection) {
                $currentClassStmt = $pdo->prepare('SELECT school_id, class_id FROM users WHERE id=? AND role=\'user\'');
                $currentClassStmt->execute([$user['id']]);
                $currentClass = $currentClassStmt->fetch();
                if ($currentClass) {
                    $classId = $currentClass['class_id'] !== null ? (int)$currentClass['class_id'] : null;
                    $classSchoolId = $currentClass['school_id'] !== null ? (int)$currentClass['school_id'] : null;
                }
            } elseif ($classIdInput !== '' && ($classId === false || $classId < 1)) {
                $errors[] = 'Kelas yang dipilih tidak valid.';
            } elseif ($classId !== null) {
                $classStmt = $pdo->prepare('SELECT c.school_id, c.status, s.status AS school_status, u.class_id AS current_class_id FROM school_classes c JOIN schools s ON s.id=c.school_id LEFT JOIN users u ON u.id=? WHERE c.id=?');
                $classStmt->execute([$user['id'], $classId]);
                $class = $classStmt->fetch();
                if (!$class || (($class['status'] !== 'active' || $class['school_status'] !== 'active') && (int)$class['current_class_id'] !== $classId)) {
                    $errors[] = 'Kelas yang dipilih sudah tidak tersedia.';
                } else {
                    $classSchoolId = (int)$class['school_id'];
                }
            }
        }

        if (!$errors) {
            $avatarFile = $_FILES['avatar'] ?? null;
            if (is_array($avatarFile) && ($avatarFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $newAvatar = store_profile_avatar($avatarFile);
                } catch (\RuntimeException $exception) {
                    $errors[] = $exception->getMessage();
                }
            }
        }
        if (!$errors) {
            try {
                if (($user['role'] ?? '') === 'user' && $schoolClassSchemaReady && $newPassword !== '') {
                    $stmt = $pdo->prepare('UPDATE users SET full_name = ?, bio = ?, avatar = COALESCE(?, avatar), school_id = ?, class_id = ?, password_hash = ? WHERE id = ?');
                    $stmt->execute([$name, $bio ?: null, $newAvatar, $classSchoolId, $classId, password_hash($newPassword, PASSWORD_DEFAULT), $user['id']]);
                } elseif (($user['role'] ?? '') === 'user' && $schoolClassSchemaReady) {
                    $stmt = $pdo->prepare('UPDATE users SET full_name = ?, bio = ?, avatar = COALESCE(?, avatar), school_id = ?, class_id = ? WHERE id = ?');
                    $stmt->execute([$name, $bio ?: null, $newAvatar, $classSchoolId, $classId, $user['id']]);
                } elseif ($newPassword !== '') {
                    $stmt = $pdo->prepare('UPDATE users SET full_name = ?, bio = ?, avatar = COALESCE(?, avatar), password_hash = ? WHERE id = ?');
                    $stmt->execute([$name, $bio ?: null, $newAvatar, password_hash($newPassword, PASSWORD_DEFAULT), $user['id']]);
                } else {
                    $stmt = $pdo->prepare('UPDATE users SET full_name = ?, bio = ?, avatar = COALESCE(?, avatar) WHERE id = ?');
                    $stmt->execute([$name, $bio ?: null, $newAvatar, $user['id']]);
                }
            } catch (Throwable $exception) {
                delete_profile_avatar($newAvatar);
                throw $exception;
            }
            $_SESSION['user']['full_name'] = $name;
            $_SESSION['user']['bio'] = $bio;
            if ($newAvatar !== null) {
                delete_profile_avatar($user['avatar'] ?? null);
                $_SESSION['user']['avatar'] = $newAvatar;
            }
            flash('success', 'Profil berhasil diperbarui.');
            redirect('profile');
        }
        $page = 'profile';
    } elseif ($action === 'enroll') {
        $user = require_login();
        if (ensure_subscription_tables($pdo) && !sub_user_school_open($pdo, (int)$user['id'])) {
            flash('error', 'Masa langganan sekolah sudah berakhir. Pendaftaran kursus baru sedang ditutup.');
            redirect('courses');
        }
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT);
        if (!$courseId) {
            flash('error', 'Kursus tidak valid.');
        } else {
            $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
            $check = $pdo->prepare("SELECT c.id, c.slug, c.title FROM courses c WHERE c.id=? AND c.is_active=1{$visibilityClause}");
            $check->execute($schoolCourseVisibilitySchemaReady ? [$courseId, $user['id']] : [$courseId]);
            $courseToEnroll = $check->fetch();
            if (!$courseToEnroll) {
                flash('error', 'Kursus tidak ditemukan atau tidak aktif.');
            } else {
                $prerequisite = course_prerequisite_locked($pdo, (int)$user['id'], (string)$courseToEnroll['slug']);
                if ($prerequisite !== null) {
                    flash('error', 'Kursus terkunci. Selesaikan dulu kursus "' . $prerequisite['title'] . '".');
                    redirect('courses');
                }
                $stmt = $pdo->prepare("INSERT INTO enrollments (user_id, course_id, status) VALUES (?, ?, 'active') ON DUPLICATE KEY UPDATE status = IF(status = 'completed', 'completed', 'active')");
                $stmt->execute([$user['id'], $courseId]);
                flash('success', 'Kursus ditambahkan ke pembelajaran Anda.');
            }
        }
        redirect('learn', ['course_id' => $courseId]);
    } elseif ($action === 'admin_review_lesson') {
        $reviewer = require_login();
        $reviewerRole = (string)($reviewer['role'] ?? '');
        if (in_array($reviewerRole, ['admin', 'super_admin'], true)) {
            $admin = $reviewer;
            $reviewPage = 'admin';
            $reviewParams = [];
            $reviewSchoolId = null;
        } elseif ($reviewerRole === 'school_admin') {
            $admin = $reviewer;
            $reviewPage = 'school-student';
            $studentId = filter_var($_POST['student_id'] ?? '', FILTER_VALIDATE_INT);
            $reviewParams = $studentId && $studentId > 0 ? ['user_id' => $studentId] : [];
            $schoolStmt = $pdo->prepare("SELECT school_id FROM users WHERE id=? AND role='school_admin' AND status='active'");
            $schoolStmt->execute([$reviewer['id']]);
            $reviewSchoolId = $schoolStmt->fetchColumn();
            if (!$reviewSchoolId || !$reviewParams) {
                flash('error', 'Akun sekolah atau pengguna yang dipilih tidak valid.');
                redirect('school-admin');
            }
        } else {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh administrator.');
        }
        if (!approval_schema_ready($pdo) || !practice_schema_ready($pdo)) {
            flash('error', 'Fitur peninjauan kode belum aktif. Jalankan migrasi persetujuan progres dan database/migrate_practice_code.sql pada database codenexa_db.');
            redirect($reviewPage, $reviewParams);
        }
        $progressId = filter_input(INPUT_POST, 'progress_id', FILTER_VALIDATE_INT) ?: 0;
        $decision = (string)($_POST['decision'] ?? '');
        $reviewNote = trim((string)($_POST['review_note'] ?? ''));
        if (!$progressId || !in_array($decision, ['approve', 'reject'], true) || mb_strlen($reviewNote) > 500) {
            $validationMessage = !$progressId
                ? 'ID pengajuan tidak terkirim. Muat ulang halaman lalu coba lagi.'
                : (!in_array($decision, ['approve', 'reject'], true)
                    ? 'Pilihan Setujui/Tolak tidak terkirim. Muat ulang halaman lalu klik tombol keputusan.'
                    : 'Catatan review melebihi batas 500 karakter.');
            flash('error', $validationMessage);
            redirect($reviewPage, $reviewParams);
        }

        try {
            $pdo->beginTransaction();
            $reviewScope = $reviewSchoolId !== null ? ' AND u.school_id=? AND lp.user_id=?' : '';
            $stmt = $pdo->prepare("SELECT lp.id, lp.user_id, lp.lesson_id, lp.xp_awarded, l.title AS lesson_title, l.xp_reward, m.course_id, c.title AS course_title FROM lesson_progress lp JOIN users u ON u.id=lp.user_id JOIN lessons l ON l.id=lp.lesson_id JOIN modules m ON m.id=l.module_id JOIN courses c ON c.id=m.course_id WHERE lp.id=? AND lp.status='pending'{$reviewScope} FOR UPDATE");
            $stmt->execute($reviewSchoolId !== null
                ? [$progressId, $reviewSchoolId, $reviewParams['user_id']]
                : [$progressId]);
            $review = $stmt->fetch();
            if (!$review) {
                $pdo->rollBack();
                flash('error', 'Pengajuan sudah ditinjau atau tidak ditemukan.');
                redirect($reviewPage, $reviewParams);
            }

            $approved = $decision === 'approve';
            $newStatus = $approved ? 'completed' : 'rejected';
            $stmt = $pdo->prepare('UPDATE lesson_progress SET status=?, reviewed_by=?, reviewed_at=NOW(), review_note=?, completed_at=? , xp_awarded=? WHERE id=? AND status=\'pending\'');
            $stmt->execute([$newStatus, $admin['id'], $reviewNote !== '' ? $reviewNote : null, $approved ? date('Y-m-d H:i:s') : null, $approved ? 1 : $review['xp_awarded'], $progressId]);
            if ($approved && !(bool)$review['xp_awarded']) {
                $xpReward = (int)$review['xp_reward'];
                $stmt = $pdo->prepare('UPDATE users SET level=FLOOR((xp + ?) / 100) + 1, xp=xp + ? WHERE id=?');
                $stmt->execute([$xpReward, $xpReward, $review['user_id']]);
            }

            $courseCompleted = false;
            if ($approved) {
                $stmt = $pdo->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN lp.status='completed' THEN 1 ELSE 0 END) AS completed FROM lessons l JOIN modules m ON m.id=l.module_id LEFT JOIN lesson_progress lp ON lp.lesson_id=l.id AND lp.user_id=? WHERE m.course_id=? AND m.is_active=1 AND l.is_active=1");
                $stmt->execute([$review['user_id'], $review['course_id']]);
                $totals = $stmt->fetch();
                $courseCompleted = (int)$totals['total'] > 0 && (int)$totals['completed'] === (int)$totals['total'];
                $activityTimestampUpdate = learning_activity_schema_ready($pdo) ? ', last_activity_at=NOW()' : '';
                $stmt = $pdo->prepare("UPDATE enrollments SET last_lesson_id=?{$activityTimestampUpdate}, status=?, completed_at=IF(?,COALESCE(completed_at,NOW()),NULL) WHERE user_id=? AND course_id=?");
                $stmt->execute([$review['lesson_id'], $courseCompleted ? 'completed' : 'active', $courseCompleted ? 1 : 0, $review['user_id'], $review['course_id']]);
            }

            $noticeTitle = !$approved
                ? 'Pengajuan progres perlu diperbaiki'
                : ($courseCompleted ? 'Kursus selesai — sertifikat tersedia' : 'Progres pembelajaran disetujui');
            $noticeMessage = $approved
                ? 'Materi "' . $review['lesson_title'] . '" disetujui. +' . (int)$review['xp_reward'] . ' XP.'
                : 'Pengajuan materi "' . $review['lesson_title'] . '" ditolak.';
            if ($approved && $courseCompleted) {
                $noticeMessage = 'Selamat! Kursus "' . $review['course_title'] . '" telah selesai. Sertifikat CodeMif Anda sudah tersedia di dashboard.';
            }
            if ($reviewNote !== '') {
                $commentPrefix = ' Komentar admin: ';
                $availableCommentLength = max(0, 500 - mb_strlen($noticeMessage) - mb_strlen($commentPrefix));
                $noticeMessage .= $commentPrefix . mb_substr($reviewNote, 0, $availableCommentLength);
            }
            $stmt = $pdo->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)');
            $stmt->execute([$review['user_id'], $noticeTitle, $noticeMessage, $approved ? 'success' : 'warning']);
            $pdo->commit();
            flash('success', $approved ? 'Progres disetujui dan XP diberikan.' : 'Pengajuan ditolak dan catatan dikirim ke pengguna.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\Logger::error('Persetujuan progres gagal disimpan', [
                'progress_id' => $progressId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', 'Peninjauan gagal disimpan. Silakan coba kembali.');
        }
        redirect($reviewPage, $reviewParams);
    } elseif ($action === 'admin_approve_all_lessons') {
        $reviewer = require_login();
        if (($reviewer['role'] ?? '') !== 'school_admin') {
            http_response_code(403);
            exit('Aksi ini hanya dapat dilakukan oleh admin sekolah.');
        }
        $studentId = filter_var($_POST['student_id'] ?? '', FILTER_VALIDATE_INT);
        $reviewParams = $studentId && $studentId > 0 ? ['user_id' => $studentId] : [];
        $schoolStmt = $pdo->prepare("SELECT school_id FROM users WHERE id=? AND role='school_admin' AND status='active'");
        $schoolStmt->execute([$reviewer['id']]);
        $reviewSchoolId = $schoolStmt->fetchColumn();
        if (!$reviewSchoolId || !$reviewParams) {
            flash('error', 'Akun sekolah atau pengguna yang dipilih tidak valid.');
            redirect('school-admin');
        }
        if (!approval_schema_ready($pdo) || !practice_schema_ready($pdo)) {
            flash('error', 'Fitur peninjauan kode belum aktif. Jalankan migrasi persetujuan progres dan database/migrate_practice_code.sql pada database codenexa_db.');
            redirect('school-student', $reviewParams);
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT lp.id, lp.user_id, lp.lesson_id, lp.xp_awarded, l.title AS lesson_title, l.xp_reward, m.course_id, c.title AS course_title FROM lesson_progress lp JOIN users u ON u.id=lp.user_id JOIN lessons l ON l.id=lp.lesson_id JOIN modules m ON m.id=l.module_id JOIN courses c ON c.id=m.course_id WHERE lp.user_id=? AND u.school_id=? AND lp.status='pending' AND lp.submitted_at IS NOT NULL AND lp.submitted_code IS NOT NULL AND lp.submitted_code<>'' ORDER BY lp.submitted_at ASC, lp.id ASC FOR UPDATE");
            $stmt->execute([$studentId, $reviewSchoolId]);
            $pending = $stmt->fetchAll();
            if (!$pending) {
                $pdo->rollBack();
                flash('error', 'Tidak ada pengajuan yang menunggu review.');
                redirect('school-student', $reviewParams);
            }

            $approvedAt = date('Y-m-d H:i:s');
            $approvedCount = 0;
            $xpTotal = 0;
            $courseLastLesson = [];
            $courseTitles = [];
            foreach ($pending as $review) {
                $stmt = $pdo->prepare("UPDATE lesson_progress SET status='completed', reviewed_by=?, reviewed_at=NOW(), completed_at=?, xp_awarded=1 WHERE id=? AND status='pending'");
                $stmt->execute([$reviewer['id'], $approvedAt, $review['id']]);
                if ($stmt->rowCount() === 0) continue;
                $approvedCount++;
                if (!(bool)$review['xp_awarded']) $xpTotal += (int)$review['xp_reward'];
                $courseLastLesson[(int)$review['course_id']] = (int)$review['lesson_id'];
                $courseTitles[(int)$review['course_id']] = $review['course_title'];
            }

            if ($approvedCount === 0) {
                $pdo->rollBack();
                flash('error', 'Tidak ada pengajuan yang menunggu review.');
                redirect('school-student', $reviewParams);
            }

            if ($xpTotal > 0) {
                $stmt = $pdo->prepare('UPDATE users SET level=FLOOR((xp + ?) / 100) + 1, xp=xp + ? WHERE id=?');
                $stmt->execute([$xpTotal, $xpTotal, $studentId]);
            }

            $activityTimestampUpdate = learning_activity_schema_ready($pdo) ? ', last_activity_at=NOW()' : '';
            $completedCourseIds = [];
            foreach ($courseLastLesson as $courseId => $lastLessonId) {
                $stmt = $pdo->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN lp.status='completed' THEN 1 ELSE 0 END) AS completed FROM lessons l JOIN modules m ON m.id=l.module_id LEFT JOIN lesson_progress lp ON lp.lesson_id=l.id AND lp.user_id=? WHERE m.course_id=? AND m.is_active=1 AND l.is_active=1");
                $stmt->execute([$studentId, $courseId]);
                $totals = $stmt->fetch();
                $courseCompleted = (int)$totals['total'] > 0 && (int)$totals['completed'] === (int)$totals['total'];
                $stmt = $pdo->prepare("UPDATE enrollments SET last_lesson_id=?{$activityTimestampUpdate}, status=?, completed_at=IF(?,COALESCE(completed_at,NOW()),NULL) WHERE user_id=? AND course_id=?");
                $stmt->execute([$lastLessonId, $courseCompleted ? 'completed' : 'active', $courseCompleted ? 1 : 0, $studentId, $courseId]);
                if ($courseCompleted) $completedCourseIds[] = $courseId;
            }

            $noticeStmt = $pdo->prepare('INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)');
            $noticeStmt->execute([
                $studentId,
                'Progres pembelajaran disetujui',
                $approvedCount . ' materi disetujui sekaligus oleh admin sekolah.' . ($xpTotal > 0 ? ' +' . $xpTotal . ' XP.' : ''),
                'success',
            ]);
            foreach ($completedCourseIds as $courseId) {
                $noticeStmt->execute([
                    $studentId,
                    'Kursus selesai — sertifikat tersedia',
                    'Selamat! Kursus "' . $courseTitles[$courseId] . '" telah selesai. Sertifikat CodeMif Anda sudah tersedia di dashboard.',
                    'success',
                ]);
            }
            $pdo->commit();
            flash('success', $approvedCount . ' pengajuan disetujui sekaligus' . ($xpTotal > 0 ? ' dan XP diberikan.' : '.'));
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\Logger::error('Persetujuan massal progres gagal disimpan', [
                'student_id' => $studentId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', 'Persetujuan massal gagal disimpan. Silakan coba kembali.');
        }
        redirect('school-student', $reviewParams);
    } elseif ($action === 'submit_lesson') {
        $user = require_login();
        if (ensure_subscription_tables($pdo) && ($user['role'] ?? '') === 'user' && !sub_user_school_open($pdo, (int)$user['id'])) {
            flash('error', 'Langganan sekolah sudah berakhir. Pengiriman materi dan kode praktik sementara dikunci.');
            redirect('courses');
        }
        $courseId = filter_input(INPUT_POST, 'course_id', FILTER_VALIDATE_INT) ?: 0;
        $lessonId = filter_input(INPUT_POST, 'lesson_id', FILTER_VALIDATE_INT) ?: 0;
        $submittedCode = $_POST['submitted_code'] ?? '';
        if (!is_string($submittedCode)) {
            flash('error', 'Kode praktik tidak valid. Silakan ketik ulang kode lalu coba lagi.');
            redirect('learn', ['course_id' => $courseId, 'lesson_id' => $lessonId]);
        }
        $submittedCode = trim($submittedCode);
        if (!approval_schema_ready($pdo) || !practice_schema_ready($pdo)) {
            flash('error', 'Fitur pengajuan praktik belum aktif. Admin perlu menjalankan migrasi persetujuan progres dan database/migrate_practice_code.sql terlebih dahulu.');
            redirect('learn', ['course_id' => $courseId, 'lesson_id' => $lessonId]);
        }
        if ($submittedCode === '' || mb_strlen($submittedCode) > 60000) {
            flash('error', 'Ketik kode praktik terlebih dahulu (maksimal 60.000 karakter).');
            redirect('learn', ['course_id' => $courseId, 'lesson_id' => $lessonId]);
        }
        $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady, 'c');
        $stmt = $pdo->prepare("SELECT l.id FROM lessons l JOIN modules m ON m.id=l.module_id JOIN courses c ON c.id=m.course_id JOIN enrollments e ON e.course_id=m.course_id WHERE l.id=? AND m.course_id=? AND c.is_active=1 AND l.is_active=1 AND m.is_active=1 AND e.user_id=?{$visibilityClause}");
        $stmt->execute($schoolCourseVisibilitySchemaReady ? [$lessonId, $courseId, $user['id'], $user['id']] : [$lessonId, $courseId, $user['id']]);
        $lesson = $stmt->fetch();
        if (!$lesson) {
            flash('error', 'Materi tidak tersedia atau kursus belum diikuti.');
            redirect('courses');
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT id, status, evidence_image, submitted_code FROM lesson_progress WHERE user_id=? AND lesson_id=? FOR UPDATE');
            $stmt->execute([$user['id'], $lessonId]);
            $progress = $stmt->fetch();
            $legacyCompletion = $progress
                && $progress['status'] === 'completed'
                && trim((string)$progress['submitted_code']) === '';
            if ($progress && $progress['status'] === 'completed' && trim((string)$progress['submitted_code']) !== '') {
                $pdo->commit();
                flash('success', 'Materi ini sudah disetujui sebelumnya.');
            } elseif ($progress && $progress['status'] === 'pending') {
                $pdo->commit();
                flash('success', 'Pengajuan materi ini sedang menunggu persetujuan admin.');
            } else {
                $oldEvidencePath = $progress['evidence_image'] ?? null;
                if ($progress) {
                    $stmt = $pdo->prepare("UPDATE lesson_progress SET status='pending', submitted_at=NOW(), reviewed_by=NULL, reviewed_at=NULL, review_note=NULL, completed_at=NULL, evidence_image=NULL, submitted_code=? WHERE id=?");
                    $stmt->execute([$submittedCode, $progress['id']]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO lesson_progress (user_id, lesson_id, status, submitted_at, submitted_code) VALUES (?, ?, 'pending', NOW(), ?)");
                    $stmt->execute([$user['id'], $lessonId, $submittedCode]);
                }
                if ($legacyCompletion) {
                    $stmt = $pdo->prepare("UPDATE lesson_progress lp JOIN lessons l ON l.id=lp.lesson_id JOIN modules m ON m.id=l.module_id SET lp.status='in_progress', lp.completed_at=NULL WHERE lp.user_id=? AND m.course_id=? AND lp.status='completed' AND (lp.submitted_code IS NULL OR lp.submitted_code='') AND lp.lesson_id<>?");
                    $stmt->execute([$user['id'], $courseId, $lessonId]);
                }
                $stmt = $pdo->prepare("UPDATE enrollments SET status='active', completed_at=NULL WHERE user_id=? AND course_id=? AND status='completed'");
                $stmt->execute([$user['id'], $courseId]);
                $pdo->commit();
                flash('success', 'Pengajuan penyelesaian materi berhasil dikirim untuk ditinjau.');
                delete_lesson_evidence($oldEvidencePath);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\Logger::error('Pengajuan progres gagal disimpan', [
                'user_id' => $user['id'],
                'lesson_id' => $lessonId,
                'message' => $exception->getMessage(),
            ]);
            flash('error', $exception instanceof \RuntimeException ? $exception->getMessage() : 'Pengajuan belum tersimpan. Silakan coba lagi.');
        }
        redirect('learn', ['course_id' => $courseId, 'lesson_id' => $lessonId]);
    }
}

if ($page === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: ' . url('login'));
    exit;
}

$user = current_user();
$user = require_active_school_admin($pdo, $user);
if ($page === 'certificate') {
    $user = require_login();
    $certificateCourseId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT) ?: 0;
    $stmt = $pdo->prepare("SELECT e.id AS enrollment_id, e.completed_at, u.full_name, c.title AS course_title FROM enrollments e JOIN users u ON u.id=e.user_id JOIN courses c ON c.id=e.course_id WHERE e.user_id=? AND e.course_id=? AND e.status='completed' AND e.completed_at IS NOT NULL");
    $stmt->execute([$user['id'], $certificateCourseId]);
    $certificate = $stmt->fetch();
    if (!$certificate) {
        flash('error', 'Sertifikat hanya tersedia untuk kursus yang sudah selesai.');
        redirect('dashboard');
    }
}
if (in_array($page, ['dashboard','courses','profile','learn','admin','ai-tutor','change-password','school-admins','school-admin','school-class','school-student'], true) && !$user) redirect('login');
if ($user && (int)($user['must_change_password'] ?? 0) === 1 && $page !== 'change-password') redirect('change-password');
if ($page === 'change-password' && $user && (int)($user['must_change_password'] ?? 0) !== 1) redirect('dashboard');
if (in_array($page, ['login','register'], true) && $user) {
    redirect((int)($user['must_change_password'] ?? 0) === 1 ? 'change-password' : 'dashboard');
}
if ($page === 'admin' && $user && !in_array($user['role'], ['admin', 'super_admin'], true)) {
    flash('error', 'Halaman ini hanya dapat diakses oleh administrator.');
    redirect('dashboard');
}
if ($page === 'school-admins' && $user && ($user['role'] ?? '') !== 'super_admin') {
    flash('error', 'Kelola Admin Sekolah hanya dapat diakses oleh Super Admin.');
    redirect('dashboard');
}
if (in_array($page, ['school-admin', 'school-class', 'school-student'], true) && $user && ($user['role'] ?? '') !== 'school_admin') {
    flash('error', 'Halaman ini hanya dapat diakses oleh admin sekolah.');
    redirect('dashboard');
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$courses = [];
$learningCourse = null;
$learningModules = [];
$learningLessons = [];
$selectedLesson = null;
$selectedLessonIndex = 0;
$learningCompletedCount = 0;
$learningPendingCount = 0;
$stats = ['enrolled' => 0, 'completed' => 0, 'lessons' => 0];
$notifications = [];
$unreadNotifications = 0;
$approvalSchemaReady = false;
$practiceSchemaReady = false;
$learningActivitySchemaReady = false;
$schoolAdminSchemaReady = school_admin_schema_ready($pdo);
$schoolAdminAccounts = [];
$schoolAdminSchools = [];
$schoolAdminSchool = null;
$schoolAdminClasses = [];
$schoolAdminClassStudents = [];
$schoolAdminClassGradeCounts = [];
$schoolAdminClassAccounts = [];
$schoolAdminAlumniAccounts = [];
$schoolAdminGradeFilter = (string)($_GET['grade'] ?? '');
$schoolAdminGradeCounts = ['X' => 0, 'XI' => 0, 'XII' => 0, 'alumni' => 0];
$schoolAdminPromotionCounts = ['X' => 0, 'XI' => 0, 'XII' => 0];
$schoolAdminClassTotal = 0;
$schoolAdminPromotionRuns = [];
$schoolAdminCourses = [];
$schoolCourseVisibilityReady = false;
$schoolAdminSelectedClass = null;
$schoolAdminSelectedStudent = null;
$schoolAdminStudentSubmissions = [];
$schoolReviewSchemaReady = false;
$chatSchemaReady = false;
$chatThreads = [];
$chatMessages = [];
$chatSelectedThread = null;
$chatUnreadCount = 0;
$adminStats = [];
$adminUsers = [];
$adminCourses = [];
$adminLearningActivity = [];
$adminPendingReviews = [];
$tutorCourses = [];
$tutorCourse = null;
$tutorMessages = [];
$dashboardCertificates = [];
$certificate = $certificate ?? null;
if ($user) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$user['id']]);
    $unreadNotifications = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare('SELECT title, message, type, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 6');
    $stmt->execute([$user['id']]);
    $notifications = $stmt->fetchAll();
}
if ($user && in_array($page, ['courses', 'ai-tutor', 'learn'], true)) {
    try {
        ensure_learning_paths($pdo);
        \App\Services\CourseCurriculumSeeder::seed($pdo);
    } catch (Throwable $exception) {
        \App\Core\Logger::error('Kurikulum kursus gagal disiapkan', [
            'message' => $exception->getMessage(),
        ]);
        flash('error', $exception instanceof \PDOException
            ? 'Materi kursus belum dapat disiapkan. Periksa koneksi database dan log aplikasi.'
            : $exception->getMessage());
    }
}
if ($user && $page === 'ai-tutor') {
    $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
    $stmt = $pdo->prepare("SELECT c.id, c.title, e.status AS enrollment_status FROM courses c LEFT JOIN enrollments e ON e.course_id=c.id AND e.user_id=? WHERE c.is_active=1{$visibilityClause} ORDER BY c.title");
    $stmt->execute($schoolCourseVisibilitySchemaReady ? [$user['id'], $user['id']] : [$user['id']]);
    $tutorCourses = $stmt->fetchAll();
    $requestedCourseId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT) ?: 0;
    foreach ($tutorCourses as $course) {
        if ((int)$course['id'] === $requestedCourseId) {
            $tutorCourse = $course;
            break;
        }
    }
    if (!$tutorCourse && $tutorCourses) $tutorCourse = $tutorCourses[0];
    if ($tutorCourse && $tutorCourse['enrollment_status'] !== null) {
        $historyKey = $user['id'] . ':' . $tutorCourse['id'];
        $tutorMessages = $_SESSION['course_tutor'][$historyKey] ?? [];
    }
}
if ($user && $page === 'admin') {
    $approvalSchemaReady = approval_schema_ready($pdo);
    $practiceSchemaReady = practice_schema_ready($pdo);
    $learningActivitySchemaReady = learning_activity_schema_ready($pdo);
    $adminStats['users'] = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE role = \'user\'')->fetchColumn();
    $adminStats['active_users'] = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'user' AND status = 'active'")->fetchColumn();
    $adminStats['courses'] = (int)$pdo->query('SELECT COUNT(*) FROM courses')->fetchColumn();
    $adminStats['active_courses'] = (int)$pdo->query('SELECT COUNT(*) FROM courses WHERE is_active = 1')->fetchColumn();
    $adminStats['enrollments'] = (int)$pdo->query('SELECT COUNT(*) FROM enrollments')->fetchColumn();
    $adminUsers = $pdo->query("SELECT id, full_name, username, email, status, created_at FROM users WHERE role = 'user' ORDER BY created_at DESC LIMIT 12")->fetchAll();
    $adminCourses = $pdo->query('SELECT c.id, c.title, c.level, c.is_active, cat.name AS category_name, COUNT(e.id) AS enrollment_count FROM courses c JOIN categories cat ON cat.id = c.category_id LEFT JOIN enrollments e ON e.course_id = c.id GROUP BY c.id ORDER BY c.created_at DESC')->fetchAll();
    if ($approvalSchemaReady && $practiceSchemaReady) {
        $adminPendingReviews = $pdo->query("SELECT lp.id, lp.user_id, lp.lesson_id, lp.submitted_at, lp.evidence_image, lp.submitted_code, u.full_name, u.username, c.title AS course_title, m.title AS module_title, l.title AS lesson_title, l.xp_reward, (SELECT COUNT(*) FROM lessons stage_l JOIN modules stage_m ON stage_m.id=stage_l.module_id WHERE stage_m.course_id=c.id AND stage_m.is_active=1 AND stage_l.is_active=1 AND (stage_m.sort_order<m.sort_order OR (stage_m.sort_order=m.sort_order AND (stage_l.sort_order<l.sort_order OR (stage_l.sort_order=l.sort_order AND stage_l.id<=l.id))))) AS lesson_number FROM lesson_progress lp JOIN users u ON u.id=lp.user_id JOIN lessons l ON l.id=lp.lesson_id JOIN modules m ON m.id=l.module_id JOIN courses c ON c.id=m.course_id WHERE lp.status='pending' ORDER BY lp.submitted_at ASC, lp.id ASC LIMIT 30")->fetchAll();
    }
    if ($learningActivitySchemaReady) {
        $adminLearningActivity = $pdo->query("SELECT u.full_name, u.username, c.id AS course_id, c.title AS course_title, e.status AS enrollment_status, e.last_activity_at, l.title AS lesson_title, m.title AS module_title, (SELECT COUNT(*) FROM lessons total_l JOIN modules total_m ON total_m.id=total_l.module_id WHERE total_m.course_id=c.id AND total_m.is_active=1 AND total_l.is_active=1) AS total_lessons, (SELECT COUNT(*) FROM lesson_progress done_lp JOIN lessons done_l ON done_l.id=done_lp.lesson_id JOIN modules done_m ON done_m.id=done_l.module_id WHERE done_lp.user_id=u.id AND done_m.course_id=c.id AND done_m.is_active=1 AND done_l.is_active=1 AND done_lp.status='completed') AS completed_lessons, (SELECT COUNT(*) FROM lesson_progress pending_lp JOIN lessons pending_l ON pending_l.id=pending_lp.lesson_id JOIN modules pending_m ON pending_m.id=pending_l.module_id WHERE pending_lp.user_id=u.id AND pending_m.course_id=c.id AND pending_m.is_active=1 AND pending_l.is_active=1 AND pending_lp.status='pending') AS pending_lessons, (SELECT COUNT(*) FROM lessons stage_l JOIN modules stage_m ON stage_m.id=stage_l.module_id WHERE stage_m.course_id=c.id AND stage_m.is_active=1 AND stage_l.is_active=1 AND (stage_m.sort_order<m.sort_order OR (stage_m.sort_order=m.sort_order AND (stage_l.sort_order<l.sort_order OR (stage_l.sort_order=l.sort_order AND stage_l.id<=l.id))))) AS current_stage FROM enrollments e JOIN users u ON u.id=e.user_id JOIN courses c ON c.id=e.course_id LEFT JOIN lessons l ON l.id=e.last_lesson_id LEFT JOIN modules m ON m.id=l.module_id WHERE e.status='active' ORDER BY e.last_activity_at DESC, e.enrolled_at DESC LIMIT 50")->fetchAll();
    }
}
if ($user && $schoolAdminSchemaReady && $page === 'school-admins') {
    $schoolAdminAccounts = $pdo->query("SELECT u.id AS user_id, s.id AS school_id, s.name AS school_name, s.status AS school_status, u.full_name, u.username, u.email, u.status AS account_status, u.created_at FROM users u JOIN schools s ON s.id=u.school_id WHERE u.role='school_admin' ORDER BY s.created_at DESC, u.created_at DESC, u.id DESC LIMIT 100")->fetchAll();
    $schoolAdminSchools = $pdo->query("SELECT id, name, status FROM schools ORDER BY name")->fetchAll();
}
if ($user && $schoolAdminSchemaReady && in_array($page, ['school-admin', 'school-class', 'school-student'], true)) {
    $stmt = $pdo->prepare("SELECT s.id, s.name, s.status FROM schools s JOIN users u ON u.school_id=s.id WHERE u.id=? AND u.role='school_admin' LIMIT 1");
    $stmt->execute([$user['id']]);
    $schoolAdminSchool = $stmt->fetch();
    if ($page === 'school-admin' && $schoolAdminSchool && $schoolStudentPromotionSchemaReady) {
        $stmt = $pdo->prepare("SELECT grade_level, COUNT(*) AS student_count FROM users WHERE school_id=? AND role='user' AND school_student_status='enrolled' GROUP BY grade_level");
        $stmt->execute([$schoolAdminSchool['id']]);
        foreach ($stmt->fetchAll() as $promotionCount) {
            if (in_array($promotionCount['grade_level'], ['X', 'XI', 'XII'], true)) {
                $schoolAdminPromotionCounts[$promotionCount['grade_level']] = (int)$promotionCount['student_count'];
            }
        }
        $stmt = $pdo->prepare('SELECT academic_year, x_promoted_count, xi_promoted_count, xii_graduated_count, created_at FROM school_grade_promotions WHERE school_id=? ORDER BY created_at DESC, id DESC LIMIT 8');
        $stmt->execute([$schoolAdminSchool['id']]);
        $schoolAdminPromotionRuns = $stmt->fetchAll();
    }
    if ($schoolAdminSchool && $schoolClassSchemaReady) {
        if (in_array($page, ['school-class', 'school-student'], true)) {
            if ($page === 'school-student') {
                $schoolReviewSchemaReady = approval_schema_ready($pdo) && practice_schema_ready($pdo);
                $studentId = filter_input(INPUT_GET, 'user_id', FILTER_VALIDATE_INT) ?: 0;
                $gradeLevelSql = $studentGradeSchemaReady ? 'u.grade_level' : 'NULL AS grade_level';
                $stmt = $pdo->prepare("SELECT u.id, u.full_name, u.username, u.email, u.avatar, u.status, {$gradeLevelSql}, c.id AS class_id, c.name AS class_name FROM users u JOIN school_classes c ON c.id=u.class_id AND c.school_id=u.school_id WHERE u.id=? AND u.school_id=? AND u.role='user' LIMIT 1");
                $stmt->execute([$studentId, $schoolAdminSchool['id']]);
                $schoolAdminSelectedStudent = $stmt->fetch();
                if (!$schoolAdminSelectedStudent) {
                    flash('error', 'Akun siswa tidak ditemukan di sekolah Anda.');
                    redirect('school-admin');
                }
                if ($schoolReviewSchemaReady) {
                    $stmt = $pdo->prepare("SELECT lp.id AS progress_id, lp.status, lp.submitted_at, lp.submitted_code, lp.review_note, lp.reviewed_at, l.title AS lesson_title, l.xp_reward, m.title AS module_title, c.title AS course_title, (SELECT COUNT(*) FROM lessons stage_l JOIN modules stage_m ON stage_m.id=stage_l.module_id WHERE stage_m.course_id=c.id AND stage_m.is_active=1 AND stage_l.is_active=1 AND (stage_m.sort_order<m.sort_order OR (stage_m.sort_order=m.sort_order AND (stage_l.sort_order<l.sort_order OR (stage_l.sort_order=l.sort_order AND stage_l.id<=l.id))))) AS lesson_number FROM lesson_progress lp JOIN lessons l ON l.id=lp.lesson_id JOIN modules m ON m.id=l.module_id JOIN courses c ON c.id=m.course_id WHERE lp.user_id=? AND lp.submitted_at IS NOT NULL AND lp.submitted_code IS NOT NULL AND lp.submitted_code<>'' ORDER BY lp.submitted_at DESC, lp.id DESC");
                    $stmt->execute([$schoolAdminSelectedStudent['id']]);
                    $schoolAdminStudentSubmissions = $stmt->fetchAll();
                }
            } else {
                $classId = filter_input(INPUT_GET, 'class_id', FILTER_VALIDATE_INT) ?: 0;
                $stmt = $pdo->prepare('SELECT id, name, status FROM school_classes WHERE id=? AND school_id=? LIMIT 1');
                $stmt->execute([$classId, $schoolAdminSchool['id']]);
                $schoolAdminSelectedClass = $stmt->fetch();
                if (!$schoolAdminSelectedClass) {
                    flash('error', 'Kelas tidak ditemukan di sekolah Anda.');
                    redirect('school-admin');
                }
                $schoolReviewSchemaReady = approval_schema_ready($pdo) && practice_schema_ready($pdo);
                $submissionCountSql = $schoolReviewSchemaReady
                    ? ", (SELECT COUNT(*) FROM lesson_progress lp WHERE lp.user_id=u.id AND lp.submitted_at IS NOT NULL AND lp.submitted_code IS NOT NULL AND lp.submitted_code<>'') AS submission_count, (SELECT COUNT(*) FROM lesson_progress lp WHERE lp.user_id=u.id AND lp.status='pending' AND lp.submitted_code IS NOT NULL AND lp.submitted_code<>'') AS pending_review_count"
                    : ', 0 AS submission_count, 0 AS pending_review_count';
                $gradeLevelSql = $studentGradeSchemaReady ? 'u.grade_level' : 'NULL AS grade_level';
                $stmt = $pdo->prepare("SELECT u.id, u.full_name, u.username, u.email, u.avatar, u.status, u.created_at, YEAR(u.created_at) AS cohort_year, {$gradeLevelSql}{$submissionCountSql} FROM users u WHERE u.school_id=? AND u.class_id=? AND u.role='user' ORDER BY u.full_name, u.id");
                $stmt->execute([$schoolAdminSchool['id'], $schoolAdminSelectedClass['id']]);
                $schoolAdminClassAccounts = $stmt->fetchAll();
                $schoolAdminClassTotal = count($schoolAdminClassAccounts);
                foreach ($schoolAdminClassAccounts as $student) {
                    $studentGrade = $student['grade_level'] ?? '';
                    if (in_array($studentGrade, ['X', 'XI', 'XII'], true)) {
                        $schoolAdminGradeCounts[$studentGrade]++;
                    }
                }
                if ($schoolStudentPromotionSchemaReady) {
                    $stmt = $pdo->prepare("SELECT u.id, u.full_name, u.username, u.email, u.status, u.created_at, YEAR(u.created_at) AS cohort_year, h.academic_year AS graduation_year FROM users u JOIN school_student_grade_history h ON h.user_id=u.id AND h.school_id=u.school_id WHERE u.school_id=? AND h.class_id=? AND h.grade_level='XII' AND u.role='user' AND u.school_student_status='graduated' ORDER BY u.full_name, u.id");
                    $stmt->execute([$schoolAdminSchool['id'], $schoolAdminSelectedClass['id']]);
                    $schoolAdminAlumniAccounts = $stmt->fetchAll();
                    $schoolAdminGradeCounts['alumni'] = count($schoolAdminAlumniAccounts);
                }
                $allowedSchoolClassFilters = ['X', 'XI', 'XII'];
                if ($schoolStudentPromotionSchemaReady) $allowedSchoolClassFilters[] = 'alumni';
                if (!in_array($schoolAdminGradeFilter, $allowedSchoolClassFilters, true)) {
                    $schoolAdminGradeFilter = '';
                }
                if ($schoolAdminGradeFilter === 'alumni') {
                    $schoolAdminClassAccounts = [];
                } elseif ($schoolAdminGradeFilter !== '') {
                    $schoolAdminClassAccounts = array_values(array_filter(
                        $schoolAdminClassAccounts,
                        static fn(array $student): bool => ($student['grade_level'] ?? '') === $schoolAdminGradeFilter
                    ));
                }
            }
        } else {
            $stmt = $pdo->prepare("SELECT id, name, status FROM school_classes WHERE school_id=? ORDER BY name");
            $stmt->execute([$schoolAdminSchool['id']]);
            $schoolAdminClasses = $stmt->fetchAll();
            $classGradeSelect = $studentGradeSchemaReady ? ', grade_level' : ', NULL AS grade_level';
            $stmt = $pdo->prepare("SELECT id, full_name, username, email, status, class_id{$classGradeSelect} FROM users WHERE school_id=? AND role='user' AND class_id IS NOT NULL ORDER BY full_name, id");
            $stmt->execute([$schoolAdminSchool['id']]);
            foreach ($stmt->fetchAll() as $student) {
                $schoolAdminClassStudents[(int)$student['class_id']][] = $student;
                $classId = (int)$student['class_id'];
                $schoolAdminClassGradeCounts[$classId] ??= ['X' => 0, 'XI' => 0, 'XII' => 0];
                $studentGrade = $student['grade_level'] ?? '';
                if (in_array($studentGrade, ['X', 'XI', 'XII'], true)) {
                    $schoolAdminClassGradeCounts[$classId][$studentGrade]++;
                }
            }
        }
    }
}
$schoolAdminClassDisplayCount = $schoolAdminGradeFilter === 'alumni'
    ? count($schoolAdminAlumniAccounts)
    : count($schoolAdminClassAccounts);
if ($user && $schoolAdminSchemaReady && $page === 'school-admin' && $schoolAdminSchool) {
    $schoolCourseVisibilityReady = $schoolCourseVisibilitySchemaReady;
    if ($schoolCourseVisibilityReady) {
        $stmt = $pdo->prepare('SELECT c.id, c.slug, c.title, c.level, c.is_active, cat.name AS category_name, (SELECT COUNT(*) FROM enrollments e WHERE e.course_id=c.id) AS enrollment_count, COALESCE(scv.is_visible, 1) AS school_visible FROM courses c JOIN categories cat ON cat.id=c.category_id LEFT JOIN school_course_visibility scv ON scv.course_id=c.id AND scv.school_id=? ORDER BY c.title');
        $stmt->execute([$schoolAdminSchool['id']]);
        $schoolAdminCourses = $stmt->fetchAll();
        $schoolAdminUnlockedIds = [];
        if (school_course_unlocks_schema_ready($pdo)) {
            $unlockedStmt = $pdo->prepare('SELECT course_id FROM school_course_unlocks WHERE school_id=?');
            $unlockedStmt->execute([$schoolAdminSchool['id']]);
            $schoolAdminUnlockedIds = array_map('intval', $unlockedStmt->fetchAll(\PDO::FETCH_COLUMN));
        }
        $schoolAdminLockableTotal = 0;
        $schoolAdminUnlockedTotal = 0;
        foreach ($schoolAdminCourses as $lockCheck) {
            if (course_prerequisite((string)$lockCheck['slug']) === null) continue;
            $schoolAdminLockableTotal++;
            if (in_array((int)$lockCheck['id'], $schoolAdminUnlockedIds, true)) $schoolAdminUnlockedTotal++;
        }
    }
}
if ($user && $page === 'dashboard') {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE user_id = ?');
    $stmt->execute([$user['id']]); $stats['enrolled'] = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM enrollments WHERE user_id = ? AND status = 'completed'");
    $stmt->execute([$user['id']]); $stats['completed'] = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND status = 'completed'");
    $stmt->execute([$user['id']]); $stats['lessons'] = (int)$stmt->fetchColumn();
    $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
    $stmt = $pdo->prepare("SELECT c.*, cat.name AS category_name, e.status AS enrollment_status FROM enrollments e JOIN courses c ON c.id=e.course_id JOIN categories cat ON cat.id=c.category_id WHERE e.user_id=? AND c.is_active=1{$visibilityClause} ORDER BY e.enrolled_at DESC LIMIT 3");
    $stmt->execute($schoolCourseVisibilitySchemaReady ? [$user['id'], $user['id']] : [$user['id']]); $courses = $stmt->fetchAll();
    $stmt = $pdo->prepare("SELECT c.id, c.title, e.completed_at FROM enrollments e JOIN courses c ON c.id=e.course_id WHERE e.user_id=? AND e.status='completed' AND e.completed_at IS NOT NULL ORDER BY e.completed_at DESC");
    $stmt->execute([$user['id']]); $dashboardCertificates = $stmt->fetchAll();
}
if ($user && $page === 'courses') {
    $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
    $stmt = $pdo->prepare("SELECT c.*, cat.name AS category_name, e.status AS enrollment_status FROM courses c JOIN categories cat ON cat.id=c.category_id LEFT JOIN enrollments e ON e.course_id=c.id AND e.user_id=? WHERE c.is_active=1{$visibilityClause} ORDER BY c.created_at DESC");
    $stmt->execute($schoolCourseVisibilitySchemaReady ? [$user['id'], $user['id']] : [$user['id']]); $courses = $stmt->fetchAll();
}
if ($user && $page === 'profile') {
    $stmt = $pdo->prepare('UPDATE users SET level=FLOOR(xp / 100) + 1 WHERE id=?');
    $stmt->execute([$user['id']]);
    $stmt = $pdo->prepare('SELECT full_name, username, email, bio, avatar, xp, level, created_at FROM users WHERE id=?');
    $stmt->execute([$user['id']]); $profile = $stmt->fetch();
}
if ($user && $page === 'learn') {
    $courseId = filter_input(INPUT_GET, 'course_id', FILTER_VALIDATE_INT) ?: 0;
    $visibilityClause = school_course_visibility_clause($schoolCourseVisibilitySchemaReady);
    $stmt = $pdo->prepare("SELECT c.*, cat.name AS category_name, e.status AS enrollment_status, e.last_lesson_id FROM courses c JOIN categories cat ON cat.id=c.category_id JOIN enrollments e ON e.course_id=c.id AND e.user_id=? WHERE c.id=? AND c.is_active=1{$visibilityClause}");
    $stmt->execute($schoolCourseVisibilitySchemaReady ? [$user['id'], $courseId, $user['id']] : [$user['id'], $courseId]);
    $learningCourse = $stmt->fetch();
    if (!$learningCourse) {
        flash('error', 'Ikuti kursus terlebih dahulu untuk membuka materinya.');
        redirect('courses');
    }
    $prerequisite = course_prerequisite_locked($pdo, (int)$user['id'], (string)$learningCourse['slug']);
    if ($prerequisite !== null) {
        flash('error', 'Kursus terkunci. Selesaikan dulu kursus "' . $prerequisite['title'] . '".');
        redirect('courses');
    }
    $reviewNoteColumn = approval_schema_ready($pdo) ? 'lp.review_note' : 'NULL AS review_note';
    $submittedCodeColumn = practice_schema_ready($pdo) ? 'lp.submitted_code' : 'NULL AS submitted_code';
    $stmt = $pdo->prepare("SELECT m.id AS module_id, m.title AS module_title, l.id AS lesson_id, l.title AS lesson_title, l.content_theory, l.code_example, l.code_language, l.code_explanation, l.exercise, l.project_task, l.duration_minutes, l.xp_reward, lp.status AS progress_status, {$reviewNoteColumn}, {$submittedCodeColumn} FROM modules m JOIN lessons l ON l.module_id=m.id LEFT JOIN lesson_progress lp ON lp.lesson_id=l.id AND lp.user_id=? WHERE m.course_id=? AND m.is_active=1 AND l.is_active=1 ORDER BY m.sort_order, l.sort_order, l.id");
    $stmt->execute([$user['id'], $courseId]);
    foreach ($stmt->fetchAll() as $lessonRow) {
        $moduleId = (int)$lessonRow['module_id'];
        if (!isset($learningModules[$moduleId])) {
            $learningModules[$moduleId] = ['title' => $lessonRow['module_title'], 'lessons' => []];
        }
        $learningModules[$moduleId]['lessons'][] = $lessonRow;
        $learningLessons[] = $lessonRow;
        if ($lessonRow['progress_status'] === 'completed') $learningCompletedCount++;
        if ($lessonRow['progress_status'] === 'pending') $learningPendingCount++;
    }
    $requestedLessonId = filter_input(INPUT_GET, 'lesson_id', FILTER_VALIDATE_INT) ?: (int)$learningCourse['last_lesson_id'];
    foreach ($learningLessons as $index => $lessonRow) {
        if ((int)$lessonRow['lesson_id'] === $requestedLessonId) {
            $selectedLesson = $lessonRow;
            $selectedLessonIndex = $index;
            break;
        }
    }
    if (!$selectedLesson && $learningLessons) $selectedLesson = $learningLessons[0];
    if ($selectedLesson) {
        $lessonStatus = (string)($selectedLesson['progress_status'] ?? 'available');
        $practiceEditorValue = in_array($lessonStatus, ['pending', 'completed'], true)
            ? ''
            : (string)($selectedLesson['submitted_code'] ?? '');
    } else {
        $practiceEditorValue = '';
    }
    if ($selectedLesson && $learningCourse['enrollment_status'] === 'active' && learning_activity_schema_ready($pdo)) {
        $stmt = $pdo->prepare("UPDATE enrollments SET last_lesson_id=?, last_activity_at=NOW() WHERE user_id=? AND course_id=? AND status='active'");
        $stmt->execute([$selectedLesson['lesson_id'], $user['id'], $courseId]);
    }
}
$chatSchemaReady = $user ? chat_rooms_schema_ready($pdo) : false;
$chatSchoolId = $user ? chat_user_school_id($pdo, (int)$user['id']) : 0;
$chatRoomList = [];
$chatContacts = [];
if ($user && $chatSchemaReady && $chatSchoolId && in_array($user['role'] ?? '', ['user', 'school_admin'], true)) {
    try {
        $chatUserId = (int)$user['id'];
        $chatGroupId = chat_ensure_room($pdo, $chatSchoolId, 'group', 'group', 'Grup Sekolah');
        chat_join_room($pdo, $chatGroupId, $chatUserId);
        $requestedRoomId = filter_input(INPUT_GET, 'room_id', FILTER_VALIDATE_INT) ?: 0;
        $withPeerId = filter_input(INPUT_GET, 'with', FILTER_VALIDATE_INT) ?: 0;
        if ($withPeerId) {
            $requestedRoomId = chat_direct_room($pdo, $chatSchoolId, $chatUserId, $withPeerId) ?: $requestedRoomId;
        }
        $stmt = $pdo->prepare("SELECT r.id, r.kind, r.last_message_at, m.last_read_id, m.cleared_before_id,
                pu.id AS peer_id, pu.full_name AS peer_name, pu.role AS peer_role, pu.avatar AS peer_avatar,
                (SELECT COUNT(*) FROM chat_room_messages x WHERE x.room_id=r.id AND x.id>m.last_read_id AND x.sender_id<>?) AS unread_count
            FROM chat_room_members m
            JOIN chat_rooms r ON r.id=m.room_id
            LEFT JOIN chat_room_members pm ON pm.room_id=r.id AND pm.user_id<>? AND r.kind='direct'
            LEFT JOIN users pu ON pu.id=pm.user_id AND pu.school_id=r.school_id AND pu.status='active' AND pu.role IN ('user','school_admin')
            WHERE m.user_id=? AND r.school_id=?
              AND (r.kind='group' OR pu.id IS NOT NULL)
            ORDER BY (r.kind='group') DESC, r.last_message_at IS NULL, r.last_message_at DESC, r.id DESC");
        $stmt->execute([$chatUserId, $chatUserId, $chatUserId, $chatSchoolId]);
        $chatRoomList = array_map(static function (array $row): array {
            $isGroup = $row['kind'] === 'group';
            $row['title'] = $isGroup ? 'Grup Sekolah' : ($row['peer_name'] ?: 'Pengguna');
            $row['subtitle'] = $isGroup
                ? 'Pesan dibagikan untuk admin dan semua pengguna sekolah'
                : ($row['peer_role'] === 'school_admin' ? 'Admin Sekolah' : 'Chat pribadi');
            $row['unread_count'] = (int)$row['unread_count'];
            return $row;
        }, $stmt->fetchAll());

        $selectedIndex = null;
        foreach ($chatRoomList as $index => $row) {
            if ((int)$row['id'] === $requestedRoomId) {
                $selectedIndex = $index;
                break;
            }
        }
        if ($selectedIndex === null) {
            foreach ($chatRoomList as $index => $row) {
                if ($row['kind'] === 'group') {
                    $selectedIndex = $index;
                    break;
                }
            }
        }
        if ($selectedIndex !== null) {
            $chatSelectedThread = $chatRoomList[$selectedIndex];
            if ($page === 'chat') {
                $selectedRoomId = (int)$chatSelectedThread['id'];
                $pdo->prepare('UPDATE chat_room_members SET last_read_id=(SELECT COALESCE(MAX(id),0) FROM chat_room_messages WHERE room_id=?) WHERE room_id=? AND user_id=?')
                    ->execute([$selectedRoomId, $selectedRoomId, $chatUserId]);
                $stmt = $pdo->prepare("SELECT * FROM (
                        SELECT m.id, m.sender_id, m.body AS message, m.created_at, u.full_name, u.role AS sender_role, u.avatar AS sender_avatar
                        FROM chat_room_messages m JOIN users u ON u.id=m.sender_id
                        WHERE m.room_id=? AND m.id>?
                        ORDER BY m.id DESC LIMIT 300) recent
                    ORDER BY recent.id ASC");
                $stmt->execute([$selectedRoomId, (int)$chatSelectedThread['cleared_before_id']]);
                $chatMessages = $stmt->fetchAll();
                $chatRoomList[$selectedIndex]['unread_count'] = 0;
            }
        }
        $chatUnreadCount = array_sum(array_column($chatRoomList, 'unread_count'));

        $peerIds = array_map('intval', array_column($chatRoomList, 'peer_id'));
        if (($user['role'] ?? '') === 'school_admin') {
            $stmt = $pdo->prepare("SELECT id, full_name, username, role, avatar FROM users WHERE school_id=? AND role='user' AND status='active' ORDER BY full_name ASC");
        } else {
            $stmt = $pdo->prepare("SELECT id, full_name, username, role, avatar FROM users WHERE school_id=? AND role='school_admin' AND status='active' ORDER BY full_name ASC");
        }
        $stmt->execute([$chatSchoolId]);
        $chatContacts = array_values(array_filter(
            $stmt->fetchAll(),
            static fn(array $contact): bool => !in_array((int)$contact['id'], $peerIds, true)
        ));
    } catch (\Throwable $exception) {
        \App\Core\Logger::error('Pemuat chat gagal', [
            'message' => $exception->getMessage(),
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
        ]);
        $chatSchemaReady = false;
        $chatRoomList = [];
        $chatContacts = [];
        $chatMessages = [];
        $chatSelectedThread = null;
        $chatUnreadCount = 0;
    }
}
if ($user && ($_GET['chat_api'] ?? '') === 'messages') {
    $apiRoomId = filter_input(INPUT_GET, 'room_id', FILTER_VALIDATE_INT) ?: 0;
    $apiAfter = filter_input(INPUT_GET, 'after', FILTER_VALIDATE_INT) ?: 0;
    $apiUserId = (int)$user['id'];
    $apiSchoolId = chat_user_school_id($pdo, $apiUserId);
    if (!$apiSchoolId || !$apiRoomId || !chat_rooms_schema_ready($pdo) || !chat_room_for_user($pdo, $apiRoomId, $apiUserId, $apiSchoolId)) {
        chat_json(['ok' => false, 'error' => 'Ruang chat tidak ditemukan.'], 403);
    }
    $apiClearedStmt = $pdo->prepare('SELECT cleared_before_id FROM chat_room_members WHERE room_id=? AND user_id=?');
    $apiClearedStmt->execute([$apiRoomId, $apiUserId]);
    $apiAfter = max($apiAfter, (int)($apiClearedStmt->fetchColumn() ?: 0));
    $apiStmt = $pdo->prepare("SELECT m.id, m.sender_id, m.body AS message, m.created_at, u.full_name, u.role AS sender_role, u.avatar AS sender_avatar
        FROM chat_room_messages m JOIN users u ON u.id = m.sender_id
        WHERE m.room_id = ? AND m.id > ?
        ORDER BY m.id ASC LIMIT 100");
    $apiStmt->execute([$apiRoomId, $apiAfter]);
    $apiRows = $apiStmt->fetchAll();
    $apiMessages = [];
    foreach ($apiRows as $row) {
        $mine = (int)$row['sender_id'] === $apiUserId;
        $apiName = $row['sender_role'] === 'school_admin' ? 'Admin' : ($row['full_name'] ?: 'Siswa');
        $apiMessages[] = [
            'id' => (int)$row['id'],
            'mine' => $mine,
            'name' => $apiName,
            'avatar' => $mine ? '' : chat_avatar_html((int)$row['sender_id'], $row['sender_avatar'] ?? null, (string)$row['full_name'], 'chat-msg-avatar'),
            'text' => (string)$row['message'],
            'time' => date('H:i', strtotime((string)$row['created_at'])),
        ];
    }
    if ($apiRows) {
        $pdo->prepare('UPDATE chat_room_members SET last_read_id=(SELECT COALESCE(MAX(id),0) FROM chat_room_messages WHERE room_id=?) WHERE room_id=? AND user_id=?')
            ->execute([$apiRoomId, $apiRoomId, $apiUserId]);
    }
    chat_json(['ok' => true, 'messages' => $apiMessages]);
}
$schoolAdminSubscription = null;
$subscriptionStudentCount = 0;
$subscriptionPrices = [];
if ($user && ($user['role'] ?? '') === 'school_admin' && ensure_subscription_tables($pdo)) {
    try {
        $subSchoolStmt = $pdo->prepare('SELECT school_id FROM users WHERE id=?');
        $subSchoolStmt->execute([(int)$user['id']]);
        $subSchoolId = (int)($subSchoolStmt->fetchColumn() ?: 0);
        if ($subSchoolId) {
            sub_due_notice($pdo, (int)$user['id'], $subSchoolId);
            $schoolAdminSubscription = sub_get_school($pdo, $subSchoolId);
            $subCountStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE school_id=? AND role='user' AND status='active'");
            $subCountStmt->execute([$subSchoolId]);
            $subscriptionStudentCount = (int)$subCountStmt->fetchColumn();
            $subscriptionPrices = [
                'monthly' => sub_setting($pdo, 'price_monthly'),
                'semester' => sub_setting($pdo, 'price_semester'),
                'yearly' => sub_setting($pdo, 'price_yearly'),
            ];
        }
    } catch (\Throwable $exception) {
        \App\Core\Logger::error('Data langganan gagal dimuat', ['message' => $exception->getMessage()]);
        $schoolAdminSubscription = null;
    }
}
$studentSubLocked = false;
if ($user && ($user['role'] ?? '') === 'user' && ensure_subscription_tables($pdo)) {
    $studentSubLocked = !sub_user_school_open($pdo, (int)$user['id']);
}
$levelLabels = ['beginner' => 'Pemula', 'intermediate' => 'Menengah', 'advanced' => 'Mahir'];
$pageTitles = [
    'dashboard' => 'Dashboard',
    'courses' => 'Jelajahi Kursus',
    'profile' => 'Profil Saya',
    'learn' => 'Ruang Belajar',
    'certificate' => 'Sertifikat Kelulusan',
    'admin' => 'Panel Admin',
    'change-password' => 'Ganti Password',
    'school-admins' => 'Kelola Admin Sekolah',
    'school-admin' => 'Panel Admin Sekolah',
    'school-class' => 'Akun Kelas',
    'school-student' => 'Hasil Praktik Siswa',
    'chat' => 'Chat',
    'ai-tutor' => 'Tutor AI Kursus',
];
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(ucfirst($page)) ?> — CodeMif</title>
<link rel="stylesheet" href="<?= e($baseUrl) ?>/assets/css/app.css?v=20261202-auth-transition-4">
<link rel="stylesheet" href="<?= e($baseUrl) ?>/assets/css/password-visibility.css?v=20261021-1">
<?php if (in_array($page, ['school-admins', 'school-admin', 'school-class', 'school-student', 'chat'], true)): ?><link rel="stylesheet" href="<?= e($baseUrl) ?>/assets/css/school-admins.css?v=20261202-chat-avatar-overflow-2"><?php endif; ?>
<script defer src="<?= e($baseUrl) ?>/assets/js/app.js?v=20261202-auth-typewriter-3"></script>
<?php if ($page === 'admin' && ($user['role'] ?? '') === 'super_admin'): ?>
<script defer src="<?= e($baseUrl) ?>/assets/ocr/tesseract.min.js?v=6.0.1"></script>
<script defer src="<?= e($baseUrl) ?>/assets/js/subscription-payment-ocr.js?v=20261202-mobile-ocr-3"></script>
<?php endif; ?>
<script type="speculationrules">
{
  "prerender": [
    {
      "where": {
        "and": [
          { "href_matches": "/*" },
          { "not": { "href_matches": "*logout*" } },
          { "selector_matches": ".mobile-tabbar a" },
          { "not": { "selector_matches": "a[download], [data-no-prerender], .mobile-tabbar-logout" } }
        ]
      },
      "eagerness": "eager"
    },
    {
      "where": {
        "and": [
          { "href_matches": "/*" },
          { "not": { "href_matches": "*logout*" } },
          { "not": { "selector_matches": "a[download], [data-no-prerender]" } }
        ]
      },
      "eagerness": "moderate"
    }
  ]
}
</script>
<script src="https://cdn.jsdelivr.net/npm/@hotwired/turbo@8.0.12/dist/turbo.es2017-umd.js"></script>
<script>
(function () {
  if (!window.Turbo) return;
  Turbo.session.drive = false;
  document.addEventListener('turbo:before-render', function (event) {
    if (!document.startViewTransition || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var isAuthNavigation = document.querySelector('.auth-layout')
      && event.detail.newBody.querySelector('.auth-layout');
    if (isAuthNavigation) document.documentElement.classList.add('auth-page-transition');
    event.preventDefault();
    var transition = document.startViewTransition(function () { event.detail.resume(); });
    if (isAuthNavigation) {
      var removeTransitionClass = function () {
        document.documentElement.classList.remove('auth-page-transition');
      };
      transition.finished.then(removeTransitionClass, removeTransitionClass);
    }
  });
})();
</script>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif&family=Geist+Mono:wght@400;500&display=swap"></head>
<body class="<?= $page === 'certificate' ? 'certificate-page' : '' ?>">
<?php if ($user): ?>
<div class="app-shell">
<aside class="sidebar" id="sidebar">
  <a class="brand" href="<?= e(url('dashboard')) ?>" data-turbo="true"><span class="brand-mark">&lt;/&gt;</span><span>Code<span>Mif</span><small>LEARN · BUILD · GROW</small></span></a>
  <div class="nav-label">MENU UTAMA</div>
  <nav class="nav">
    <?php if (($user['role'] ?? '') !== 'super_admin'): ?><a class="<?= $page==='dashboard'?'active':'' ?>" href="<?= e(url('dashboard')) ?>" data-turbo="true"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg></span> Dashboard</a><?php endif; ?>
    <?php if (($user['role'] ?? '') !== 'super_admin'): ?><a class="<?= $page==='courses'?'active':'' ?>" href="<?= e(url('courses')) ?>" data-turbo="true"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg></span> Jelajahi Kursus</a><?php endif; ?>
    <?php if (($user['role'] ?? '') !== 'super_admin'): ?><a class="<?= $page==='ai-tutor'?'active':'' ?>" href="<?= e(url('ai-tutor')) ?>"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/></svg></span> Tutor AI Kursus</a><?php endif; ?>
    <a class="<?= $page==='profile'?'active':'' ?>" href="<?= e(url('profile')) ?>" data-turbo="true"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg></span> Profil Saya</a>
        <?php if ($chatSchemaReady && in_array($user['role'], ['user','school_admin'], true)): ?><a class="<?= $page==='chat'?'active':'' ?>" href="<?= e(url('chat')) ?>"><span class="nav-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></span> Chat<?php if ($chatUnreadCount > 0): ?><b class="nav-chat-badge"><?= $chatUnreadCount > 99 ? '99+' : $chatUnreadCount ?></b><?php endif; ?></a><?php endif; ?>
        <?php if (in_array($user['role'], ['admin', 'super_admin'], true)): ?><a class="<?= $page==='admin'?'active':'' ?>" href="<?= e(url('admin')) ?>"><span>⚙</span> <?= $user['role'] === 'super_admin' ? 'Panel Super Admin' : 'Panel Admin' ?></a><?php endif; ?>
        <?php if ($user['role'] === 'super_admin'): ?><a class="<?= $page==='school-admins'?'active':'' ?>" href="<?= e(url('school-admins')) ?>"><span>♙</span> Kelola Admin Sekolah</a><?php elseif ($user['role'] === 'school_admin'): ?><a class="<?= in_array($page, ['school-admin', 'school-class', 'school-student'], true)?'active':'' ?>" href="<?= e(url('school-admin')) ?>"><span>⚙</span> Panel Admin Sekolah</a><?php endif; ?>
  </nav>
  <div class="sidebar-bottom"><div class="mini-user"><div class="avatar"><?php if (!empty($user['avatar'])): ?><img src="<?= e(url('profile-image')) ?>" alt="Foto profil <?= e($user['full_name']) ?>"><?php else: ?><?= e(mb_strtoupper(mb_substr($user['full_name'],0,1))) ?><?php endif; ?></div><div><b><?= e($user['full_name']) ?></b><small><?= e($user['role']) ?></small></div></div><a class="logout-link" href="<?= e(url('logout')) ?>" data-confirm="Yakin ingin keluar?">↪ Keluar</a></div>
</aside>
<main class="main-area">
<header class="topbar">
<button class="menu-toggle" id="menuToggle" aria-label="Buka menu">☰</button>
<div class="topbar-title"><div class="eyebrow">RUANG BELAJAR ANDA</div><h1><?= e($pageTitles[$page] ?? 'CodeMif') ?></h1></div>
<div class="topbar-actions">
<div class="notification-wrap" id="notificationWrap">
<button class="notification-button" id="notificationToggle" type="button" aria-label="Notifikasi" aria-haspopup="true" aria-expanded="false" aria-controls="notificationPanel"><span aria-hidden="true">&#128276;</span><?php if ($unreadNotifications): ?><span class="notification-count"><?= $unreadNotifications > 99 ? '99+' : $unreadNotifications ?></span><?php endif; ?></button>
<section class="notification-panel" id="notificationPanel" aria-label="Notifikasi" hidden>
<div class="notification-heading"><strong>Notifikasi</strong><span><?= $unreadNotifications ?> belum dibaca</span></div>
<div class="notification-list">
<?php if (!$notifications): ?>
<p class="notification-empty">Belum ada notifikasi.</p>
<?php else: foreach ($notifications as $notification): ?>
<?php $rejectedNotification = $notification['type'] === 'warning' || str_contains($notification['title'], 'perlu diperbaiki') || str_contains($notification['message'], 'ditolak'); ?>
<article class="notification-item <?= $notification['is_read'] ? '' : 'unread' ?> <?= $rejectedNotification ? 'rejected' : '' ?>"<?php if ($rejectedNotification): ?> style="border-left:4px solid #dc2626;background:#fff1f1;"<?php endif; ?>>
<span class="notification-dot" aria-hidden="true"<?php if ($rejectedNotification): ?> style="background:#dc2626;box-shadow:0 0 0 3px #fee2e2;"<?php endif; ?>></span>
<div>
<h2<?php if ($rejectedNotification): ?> style="color:#b91c1c;"<?php endif; ?>><?= e($notification['title']) ?><?php if ($rejectedNotification): ?> <span class="notification-rejected-label" style="display:inline-block;margin-left:4px;padding:2px 6px;border-radius:999px;background:#dc2626;color:#fff;font-size:9px;font-weight:800;">DITOLAK</span><?php endif; ?></h2>
<p><?= e($notification['message']) ?></p>
<?php if (str_contains($notification['title'], 'sertifikat tersedia')): ?><a class="notification-certificate-link" href="<?= e(url('dashboard')) ?>#certificates">Klaim sertifikat →</a><?php endif; ?>
<time><?= e(date('d M Y, H:i', strtotime($notification['created_at']))) ?></time>
</div>
</article>
<?php endforeach; endif; ?>
</div>
<form method="post" class="notification-footer"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="read_notifications"><input type="hidden" name="return_page" value="<?= e($page) ?>"><?php if (in_array($page, ['learn', 'ai-tutor'], true) && isset($_GET['course_id'])): ?><input type="hidden" name="course_id" value="<?= (int)$_GET['course_id'] ?>"><?php endif; ?><button type="submit" <?= $unreadNotifications ? '' : 'disabled' ?>>Tandai semua dibaca</button></form>
</section>
</div>
<a class="top-user top-user-avatar" href="<?= e(url('profile')) ?>" aria-label="Buka profil <?= e($user['full_name']) ?>" title="Profil saya"><span class="top-user-avatar-fallback" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($user['full_name'],0,1))) ?></span><?php if (!empty($user['avatar'])): ?><img src="<?= e(url('profile-image')) ?>" alt="" onerror="this.remove()"><?php endif; ?><span class="online-dot" aria-hidden="true"></span></a>
</div>
</header>
<div class="content">
<?php if (!empty($studentSubLocked)): ?><div class="alert error sub-lock-banner" role="status"><strong>Langganan sekolah sudah berakhir.</strong> Pengiriman materi, kode praktik, dan AI Tutor sementara dikunci. Progres dan sertifikatmu tetap bisa dilihat. Hubungi admin sekolah untuk memperpanjang.</div><?php endif; ?>
<?php if ($flash): ?><div class="alert <?= e($flash['type']) ?> flash-autohide" role="status"><?= e($flash['message']) ?></div><script>(function(){var el=document.querySelector('.flash-autohide');if(!el)return;setTimeout(function(){el.style.transition='opacity .5s ease, transform .5s ease';el.style.opacity='0';el.style.transform='translateY(-6px)';setTimeout(function(){el.remove();},500);},5000);})();</script><?php endif; ?>
<?php if ($errors): ?><div class="alert error"><?php foreach ($errors as $error): ?><div><?= e($error) ?></div><?php endforeach; ?></div><?php endif; ?>

<?php if ($page === 'chat'): ?>
<section class="chat-page">
  <?php if (!$chatSchemaReady): ?>
  <div class="admin-migration-notice"><strong>Fitur chat belum aktif</strong><p>Jalankan migrasi <code>database/migrate_chat_rooms.sql</code> pada database yang dipilih di phpMyAdmin, lalu muat ulang halaman ini.</p></div>
  <?php else: ?>
  <div class="chat-layout">
    <aside class="chat-list-panel" aria-label="Daftar chat">
      <div class="chat-list-section">
        <p class="chat-list-label">Ruang chat</p>
        <?php foreach ($chatRoomList as $chatRoomItem): $chatRoomActive = $chatSelectedThread && (int)$chatRoomItem['id'] === (int)$chatSelectedThread['id']; ?>
        <a class="chat-list-item<?= $chatRoomActive ? ' active' : '' ?>" href="<?= e(url('chat', ['room_id' => (int)$chatRoomItem['id']])) ?>">
          <?= $chatRoomItem['kind'] === 'group' ? '<span class="chat-list-avatar">#</span>' : chat_avatar_html((int)$chatRoomItem['peer_id'], $chatRoomItem['peer_avatar'] ?? null, (string)$chatRoomItem['title'], 'chat-list-avatar') ?>
          <span class="chat-list-text"><strong><?= e($chatRoomItem['title']) ?></strong><small><?= e($chatRoomItem['subtitle']) ?></small></span>
          <?php if ($chatRoomItem['unread_count'] > 0): ?><b class="chat-list-badge"><?= (int)$chatRoomItem['unread_count'] ?></b><?php endif; ?>
        </a>
        <?php endforeach; ?>
      </div>
      <div class="chat-list-section">
        <p class="chat-list-label"><?= ($user['role'] ?? '') === 'school_admin' ? 'Siswa' : 'Admin Sekolah' ?></p>
        <?php foreach ($chatContacts as $chatContact): ?>
        <a class="chat-list-item" href="<?= e(url('chat', ['with' => (int)$chatContact['id']])) ?>">
          <?= chat_avatar_html((int)$chatContact['id'], $chatContact['avatar'] ?? null, (string)$chatContact['full_name'], 'chat-list-avatar') ?>
          <span class="chat-list-text"><strong><?= e($chatContact['full_name']) ?></strong><small>@<?= e($chatContact['username']) ?></small></span>
        </a>
        <?php endforeach; ?>
        <?php if (!$chatContacts): ?><p class="chat-list-empty">Tidak ada kontak baru.</p><?php endif; ?>
      </div>
      <form method="post" action="<?= e(url('chat')) ?>" class="chat-start-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="room_start">
        <label>Chat pribadi dengan username<input name="username" maxlength="40" placeholder="contoh: tuah" autocomplete="off" required></label>
        <button class="btn btn-primary" type="submit">Mulai chat</button>
      </form>
    </aside>
    <section class="chat-room tutor-chat">
      <?php if (!$chatSelectedThread): ?>
      <div class="chat-empty-room"><div class="chat-empty-icon"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H6l-3 2.5v-8A7.5 7.5 0 0 1 10.5 6h2A7.5 7.5 0 0 1 20 13.5"/><path d="M8 11h7M8 14.5h5"/></svg></div><h2>Ruang chat belum tersedia</h2><p>Tambahkan siswa atau admin aktif agar ruang chat sekolah dapat dibuat.</p></div>
      <?php else: ?>
      <header class="chat-room-header tutor-chat-heading">
        <div class="tutor-chat-identity">
          <?php if ($chatSelectedThread['kind'] === 'direct' && !empty($chatSelectedThread['peer_id'])): ?><?= chat_avatar_html((int)$chatSelectedThread['peer_id'], $chatSelectedThread['peer_avatar'] ?? null, (string)$chatSelectedThread['peer_name'], 'chat-header-avatar tutor-avatar') ?><?php else: ?><span class="chat-header-logo"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H6l-3 2.5v-8A7.5 7.5 0 0 1 10.5 6h2A7.5 7.5 0 0 1 20 13.5"/><path d="M8 11h7M8 14.5h5"/></svg></span><?php endif; ?>
          <span class="tutor-status-dot"></span>
          <span class="tutor-chat-title"><strong><?= e($chatSelectedThread['title']) ?></strong></span>
        </div>
        <form method="post" class="chat-delete-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="room_clear"><input type="hidden" name="thread_id" value="<?= (int)$chatSelectedThread['id'] ?>"><button type="submit" data-confirm="Hapus riwayat chat dari profil Anda? Pesan tetap terlihat oleh pengguna lain." aria-label="Hapus riwayat chat saya" title="Hapus Chat Saya"><img src="<?= e($baseUrl) ?>/assets/images/trash-icon.png" alt="" width="18" height="18"></button></form>
      </header>
      <div class="chat-messages tutor-messages<?= !$chatMessages ? ' is-empty' : '' ?>" id="chatMessages" data-last-id="<?= $chatMessages ? (int)$chatMessages[array_key_last($chatMessages)]['id'] : (int)($chatSelectedThread['cleared_before_id'] ?? 0) ?>">
      <?php if (!$chatMessages): ?>
      <div class="chat-empty-messages"></div>
      <?php else: $previousChatDate = ''; foreach ($chatMessages as $message): ?>
      <?php
        $messageTimestamp = strtotime($message['created_at']);
        $chatDate = date('Y-m-d', $messageTimestamp);
        $monthNames = ['Jan'=>'Jan','Feb'=>'Feb','Mar'=>'Mar','Apr'=>'Apr','May'=>'Mei','Jun'=>'Jun','Jul'=>'Jul','Aug'=>'Ags','Sep'=>'Sep','Oct'=>'Okt','Nov'=>'Nov','Dec'=>'Des'];
        $chatDateLabel = date('d ', $messageTimestamp) . ($monthNames[date('M', $messageTimestamp)] ?? date('M', $messageTimestamp)) . date(' Y', $messageTimestamp);
        $mine = (int)$message['sender_id'] === (int)$user['id'];
        $displayName = $message['sender_role'] === 'school_admin' ? 'Admin' : ($message['full_name'] ?: 'Siswa');
      ?>
      <?php if ($chatDate !== $previousChatDate): ?><div class="chat-date-divider"><span><?= e($chatDateLabel) ?></span></div><?php $previousChatDate = $chatDate; endif; ?>
      <article class="chat-message tutor-message <?= $mine ? 'mine user' : 'assistant' ?>">
        <div class="chat-msg-head"><?= $mine ? '' : chat_avatar_html((int)$message['sender_id'], $message['sender_avatar'] ?? null, (string)$message['full_name'], 'chat-msg-avatar') ?><strong><?= e($mine ? 'Kamu' : $displayName) ?></strong></div>
        <p><?= nl2br(e($message['message'])) ?></p>
        <time><?= e(date('H:i', $messageTimestamp)) ?></time>
      </article>
      <?php endforeach; endif; ?>
      </div>
      <form method="post" action="<?= e(url('chat')) ?>" class="chat-compose chat-submit-form" id="chatSendForm" novalidate>
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="room_send">
        <input type="hidden" name="thread_id" value="<?= (int)$chatSelectedThread['id'] ?>">
        <div class="chat-compose-row">
          <div class="chat-compose-field">
            <button type="button" class="chat-emoji-toggle" aria-label="Pilih emoji" aria-expanded="false" title="Emoji">☺</button>
            <textarea id="chatMessageInput" name="message" maxlength="2000" rows="1" placeholder="Tulis pesan..."></textarea>
            <div class="chat-emoji-picker" aria-label="Daftar emoji" hidden>
              <?php foreach (['😀','😄','😁','😂','😊','😍','🥰','😎','🤔','😢','😭','😡','👍','👎','👏','🙌','🙏','🔥','✨','🎉','❤️','💚','💡','✅','❓','👋','🚀','📚'] as $emoji): ?><button type="button" data-emoji="<?= e($emoji) ?>" aria-label="Tambahkan emoji <?= e($emoji) ?>"><?= e($emoji) ?></button><?php endforeach; ?>
            </div>
          </div>
          <button class="chat-send-button" type="submit" id="chatSendButton" aria-label="Kirim pesan"><b>➤</b></button>
        </div>
      </form>
      <?php endif; ?>
    </section>
  </div>
  <?php endif; ?>
</section>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var box = document.getElementById('chatMessages');
  if (box) box.scrollTop = box.scrollHeight;
  var textarea = document.querySelector('.chat-compose textarea');
  var sendForm = document.getElementById('chatSendForm');
  if (textarea) textarea.addEventListener('keydown', function (event) {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      if (this.value.trim() !== '' && sendForm) {
        sendForm.requestSubmit();
      }
    }
  });
  if (sendForm && textarea) {
    var chatSendButton = document.getElementById('chatSendButton');
    var keepChatSendIcon = function () {
      if (!chatSendButton) return;
      chatSendButton.disabled = false;
      var buttonText = chatSendButton.textContent.toLowerCase();
      if (chatSendButton.querySelector('b') === null || /memproses|mengirim|menyiapkan/.test(buttonText)) {
        chatSendButton.innerHTML = '<span style="display:none">Kirim Pesan</span><b style="font-style:normal">➤</b>';
      }
    };
    keepChatSendIcon();
    if (window.MutationObserver && chatSendButton) {
      new MutationObserver(keepChatSendIcon).observe(chatSendButton, {
        childList: true,
        characterData: true,
        subtree: true,
        attributes: true
      });
    }
    sendForm.addEventListener('submit', function (event) {
      var sendButton = document.getElementById('chatSendButton');
      if (!textarea.value.trim()) {
        event.preventDefault();
        return;
      }
      if (sendButton) {
        sendButton.disabled = false;
        sendButton.innerHTML = '<span style="display:none">Kirim Pesan</span><b style="font-style:normal">➤</b>';
      }
      window.setTimeout(function () {
        textarea.value = '';
      }, 0);
    });
  }
  var emojiToggle = document.querySelector('.chat-emoji-toggle');
  var emojiPicker = document.querySelector('.chat-emoji-picker');
  if (emojiToggle && emojiPicker && textarea) {
    var positionEmojiPicker = function () {
      if (emojiPicker.hasAttribute('hidden')) return;
      var toggleRect = emojiToggle.getBoundingClientRect();
      var pickerWidth = Math.min(280, window.innerWidth - 16);
      var pickerHeight = emojiPicker.offsetHeight || 220;
      var left = Math.max(8, Math.min(toggleRect.left, window.innerWidth - pickerWidth - 8));
      var bottom = window.innerHeight - toggleRect.top + 8;
      if (toggleRect.top - pickerHeight - 8 < 8) {
        bottom = Math.max(8, window.innerHeight - toggleRect.bottom - pickerHeight + 8);
      }
      emojiPicker.style.position = 'fixed';
      emojiPicker.style.left = left + 'px';
      emojiPicker.style.top = 'auto';
      emojiPicker.style.bottom = bottom + 'px';
      emojiPicker.style.width = pickerWidth + 'px';
    };
    emojiToggle.addEventListener('click', function () {
      var isHidden = emojiPicker.hasAttribute('hidden');
      emojiPicker.toggleAttribute('hidden');
      emojiToggle.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
      if (isHidden) window.requestAnimationFrame(positionEmojiPicker);
    });
    emojiPicker.addEventListener('click', function (event) {
      var emojiButton = event.target.closest('[data-emoji]');
      if (!emojiButton) return;
      var start = textarea.selectionStart;
      var end = textarea.selectionEnd;
      var value = textarea.value;
      textarea.value = value.slice(0, start) + emojiButton.dataset.emoji + value.slice(end);
      var cursor = start + emojiButton.dataset.emoji.length;
      textarea.setSelectionRange(cursor, cursor);
      textarea.focus();
    });
    window.addEventListener('resize', positionEmojiPicker);
    document.addEventListener('click', function (event) {
      if (!event.target.closest('.chat-emoji-toggle') && !event.target.closest('.chat-emoji-picker')) {
        emojiPicker.setAttribute('hidden', '');
        emojiToggle.setAttribute('aria-expanded', 'false');
      }
    });
  }
});
</script>
<script>
(function () {
  var form = document.getElementById('chatSendForm');
  var box = document.getElementById('chatMessages');
  var input = document.getElementById('chatMessageInput');
  var button = document.getElementById('chatSendButton');
  if (!form || !box || !input) return;
  var roomField = form.querySelector('input[name="thread_id"]');
  var roomId = roomField ? roomField.value : '';
  var lastId = parseInt(box.getAttribute('data-last-id') || '0', 10) || 0;
  var seen = {};

  function scrollBottom() { box.scrollTop = box.scrollHeight; }
  function nearBottom() { return box.scrollHeight - box.scrollTop - box.clientHeight < 120; }
  function showError(text) {
    var content = document.querySelector('.content');
    if (!content) return;
    var note = document.createElement('div');
    note.className = 'alert error';
    note.setAttribute('role', 'status');
    note.textContent = text;
    content.insertBefore(note, content.firstChild);
    setTimeout(function () { note.remove(); }, 5000);
  }
  function appendMessage(m) {
    if (!m || seen[m.id]) return;
    seen[m.id] = true;
    if (m.id > lastId) lastId = m.id;
    var empty = box.querySelector('.chat-empty-messages');
    if (empty) empty.remove();
    box.classList.remove('is-empty');
    var art = document.createElement('article');
    art.className = 'chat-message tutor-message ' + (m.mine ? 'mine user' : 'assistant');
    var head = document.createElement('div');
    head.className = 'chat-msg-head';
    if (!m.mine && m.avatar) head.insertAdjacentHTML('beforeend', m.avatar);
    var name = document.createElement('strong');
    name.textContent = m.mine ? 'Kamu' : m.name;
    head.appendChild(name);
    var p = document.createElement('p');
    p.style.whiteSpace = 'pre-wrap';
    p.textContent = m.text;
    var time = document.createElement('time');
    time.textContent = m.time;
    art.appendChild(head);
    art.appendChild(p);
    art.appendChild(time);
    box.appendChild(art);
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    var text = input.value.trim();
    if (!text) return;
    if (button) button.disabled = true;
    var payload = new FormData(form);
    fetch(form.action, {
      method: 'POST',
      body: payload,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'fetch' }
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res.ok && res.message) {
          appendMessage(res.message);
          input.value = '';
          scrollBottom();
        } else {
          showError(res.error || 'Pesan gagal dikirim.');
        }
      })
      .catch(function () { showError('Koneksi bermasalah. Pesan belum terkirim.'); })
      .then(function () {
        if (button) button.disabled = false;
        input.focus();
      });
  });

  function poll() {
    if (document.hidden || !roomId) return;
    var url = new URL(window.location.href);
    url.search = '';
    url.searchParams.set('page', 'chat');
    url.searchParams.set('chat_api', 'messages');
    url.searchParams.set('room_id', roomId);
    url.searchParams.set('after', String(lastId));
    fetch(url.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res.ok || !res.messages || !res.messages.length) return;
        var atBottom = nearBottom();
        res.messages.forEach(appendMessage);
        if (atBottom) scrollBottom();
      })
      .catch(function () {});
  }
  setInterval(poll, 4000);
})();
</script>
<?php elseif ($page === 'admin'): ?>
<?php if (($user['role'] ?? '') === 'super_admin'): ?>
<section class="admin-section">
  <div class="section-heading"><div><h2>Langganan sekolah</h2><p>Atur masa coba gratis, harga per sekolah, dan paket setiap sekolah. Setiap perubahan dicatat.</p></div></div>
<?php $subPayAdmin = sub_payment_info($pdo); ?>
  <div class="sub-panel-head"><div><h3>Bukti pembayaran masuk</h3><p>Periksa bukti transfer dari admin sekolah, lalu setujui atau tolak.</p></div></div>
  <?php $subProofs = $pdo->query("SELECT p.id, p.plan, p.message, p.proof_path, p.status, p.review_note, p.created_at, s.name AS school_name FROM subscription_payments p JOIN schools s ON s.id = p.school_id WHERE p.status = 'pending' ORDER BY p.id ASC LIMIT 30")->fetchAll(); ?>
  <?php if (!$subProofs): ?>
  <div class="sub-empty">Tidak ada bukti yang menunggu pemeriksaan.</div>
  <?php else: ?>
  <?php $ocrPlanPrices = []; foreach (array_keys(SUB_PLAN_MONTHS) as $ocrPlan) { $ocrPlanPrices[$ocrPlan] = sub_setting($pdo, 'price_' . $ocrPlan); } ?>
  <div class="proof-grid" data-ocr-assets="<?= e($baseUrl) ?>/assets/ocr">
    <?php foreach ($subProofs as $pr): ?>
    <?php $ocrExpectedAmount = (int)($ocrPlanPrices[$pr['plan']] ?? 0); ?>
    <article class="proof-card proof-<?= e($pr['status']) ?>" data-payment-ocr data-ocr-price="<?= $ocrExpectedAmount ?>" data-ocr-account-number="<?= e($subPayAdmin['account_number']) ?>" data-ocr-account-name="<?= e($subPayAdmin['account_name']) ?>">
      <a class="proof-thumb" href="<?= e($baseUrl . '/' . $pr['proof_path']) ?>" target="_blank" rel="noopener"><img data-ocr-image src="<?= e($baseUrl . '/' . $pr['proof_path']) ?>" alt="Bukti pembayaran <?= e($pr['school_name']) ?>"></a>
      <div class="proof-body">
        <div class="proof-top">
          <strong><?= e($pr['school_name']) ?></strong>
          <span class="sub-badge sub-status-<?= e($pr['status']) ?>"><?= e(sub_status_label($pr['status'])) ?></span>
        </div>
        <small>Paket <?= e(SUB_PLAN_LABELS[$pr['plan']] ?? $pr['plan']) ?> · <?= e(date('d M Y, H:i', strtotime($pr['created_at']))) ?></small>
        <?php if (!empty($pr['message'])): ?><p class="proof-msg">&ldquo;<?= e($pr['message']) ?>&rdquo;</p><?php endif; ?>
        <?php if ($pr['status'] === 'pending'): ?>
        <div class="proof-ocr-result" data-ocr-result data-state="queued" role="status" aria-live="polite">
          <strong>Analisis OCR otomatis</strong>
          <p data-ocr-summary>Menunggu giliran analisis...</p>
          <small data-ocr-progress></small>
          <div data-ocr-details hidden></div>
          <small>Hasil OCR hanya saran, bukan bukti dana diterima. Verifikasi mutasi rekening sebelum menyetujui.</small>
          <button type="button" class="proof-ocr-button" data-ocr-retry hidden>Ulangi analisis</button>
        </div>
        <form method="post" class="proof-actions">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="sub_review_proof">
          <input type="hidden" name="proof_id" value="<?= (int)$pr['id'] ?>">
          <input type="hidden" name="decision" value="">
          <input type="text" name="review_note" maxlength="255" placeholder="Catatan (opsional)">
          <div class="proof-buttons">
            <button type="submit" class="proof-approve" onclick="this.form.elements.decision.value='approve'">Setujui</button>
            <button type="submit" class="proof-reject" onclick="this.form.elements.decision.value='reject'">Tolak</button>
          </div>
        </form>
        <?php elseif (!empty($pr['review_note'])): ?>
        <p class="proof-note">Catatan: <?= e($pr['review_note']) ?></p>
        <?php endif; ?>
      </div>
    </article>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <div class="sub-panel-head"><div><h3>Informasi pembayaran</h3><p>Ditampilkan kepada admin sekolah saat mereka perlu melakukan pembayaran.</p></div></div>
  <form method="post" enctype="multipart/form-data" class="sub-panel sub-pay-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="sub_save_payment">
    <label>Nama bank<input type="text" name="bank_name" maxlength="60" value="<?= e($subPayAdmin['bank']) ?>" placeholder="contoh: BCA"></label>
    <label>No. rekening<input type="text" name="account_number" maxlength="40" value="<?= e($subPayAdmin['account_number']) ?>" placeholder="contoh: 1234567890"></label>
    <label>Atas nama<input type="text" name="account_name" maxlength="120" value="<?= e($subPayAdmin['account_name']) ?>" placeholder="contoh: CodeMif"></label>
    <div class="sub-upload-field"><span class="sub-upload-label">Barcode / QRIS</span><label class="sub-upload"><input type="file" name="payment_qr" accept="image/png,image/jpeg,image/webp" onchange="var t=this.closest('.sub-upload').querySelector('[data-upload-name]');t.textContent=this.files.length?this.files[0].name:'PNG, JPG, atau WEBP · maks 2 MB';"><span class="sub-upload-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg></span><span class="sub-upload-text"><strong>Pilih gambar QRIS atau barcode</strong><small data-upload-name>PNG, JPG, atau WEBP · maks 2 MB</small></span></label></div>
    <?php if ($subPayAdmin['qr'] !== ''): ?>
    <label class="sub-pay-remove"><input type="checkbox" name="remove_qr" value="1"> Hapus barcode saat ini</label>
    <img class="sub-pay-qr" src="<?= e($baseUrl . '/' . $subPayAdmin['qr']) ?>" alt="Barcode pembayaran saat ini">
    <?php endif; ?>
    <button class="admin-action approve" type="submit">Simpan pembayaran</button>
  </form>
  <div class="sub-panel-head"><div><h3>Harga dan masa coba</h3><p>Berlaku untuk sekolah baru dan sekolah yang belum berbayar.</p></div></div>
  <form method="post" class="sub-panel sub-defaults-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="sub_save_defaults">
    <label>Masa coba default (hari)<input type="number" name="trial_days" min="1" max="365" value="<?= sub_setting($pdo, 'trial_days') ?>" required></label>
    <label>Bulanan per sekolah (Rp)<input type="number" name="price_monthly" min="0" value="<?= sub_setting($pdo, 'price_monthly') ?>" required></label>
    <label>6 bulan per sekolah (Rp)<input type="number" name="price_semester" min="0" value="<?= sub_setting($pdo, 'price_semester') ?>" required></label>
    <label>Tahunan per sekolah (Rp)<input type="number" name="price_yearly" min="0" value="<?= sub_setting($pdo, 'price_yearly') ?>" required></label>
    <button class="admin-action approve" type="submit">Simpan pengaturan</button>
  </form>
  <div class="sub-panel-head sub-panel-head-list"><div><h3>Daftar sekolah</h3><p>Status langganan dan paket setiap sekolah.</p></div></div>
  <div class="admin-table-wrap sub-table-wrap"><table class="admin-table">
    <thead><tr><th>Sekolah</th><th>Status</th><th>Berakhir</th><th>Siswa aktif</th><th>Atur paket</th><th>Atur masa coba</th></tr></thead>
    <tbody>
    <?php foreach ($pdo->query('SELECT id, name FROM schools ORDER BY name')->fetchAll() as $subSchool):
        $subRow = sub_get_school($pdo, (int)$subSchool['id']);
        $subCount = $pdo->prepare("SELECT COUNT(*) FROM users WHERE school_id=? AND role='user' AND status='active'");
        $subCount->execute([(int)$subSchool['id']]);
        $subRowLabel = $subRow['status'] === 'trial' ? 'Masa coba' : ($subRow['status'] === 'active' ? 'Aktif' : 'Berakhir'); ?>
      <tr>
        <td><strong><?= e($subSchool['name']) ?></strong></td>
        <td><span class="sub-badge sub-<?= e($subRow['status']) ?>"><?= e($subRowLabel) ?></span></td>
        <td><?= e(date('d M Y', (int)$subRow['ends_ts'])) ?></td>
        <td><?= (int)$subCount->fetchColumn() ?></td>
        <td>
          <form method="post" class="sub-inline-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="sub_school_update">
            <input type="hidden" name="school_id" value="<?= (int)$subSchool['id'] ?>">
            <select name="mode" data-custom-select data-custom-select-label="Paket langganan">
              <option value="monthly">Perpanjang 1 bulan</option>
              <option value="semester">Paket 6 bulan</option>
              <option value="yearly">Paket 1 tahun</option>
            </select>
            <button class="admin-action approve" type="submit">Terapkan</button>
          </form>
        </td>
        <td>
          <form method="post" class="sub-inline-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="sub_school_update">
            <input type="hidden" name="school_id" value="<?= (int)$subSchool['id'] ?>">
            <input type="hidden" name="mode" value="trial">
            <input type="number" name="trial_days" min="1" max="365" value="<?= sub_setting($pdo, 'trial_days') ?>" required>
            <button class="admin-action" type="submit">Atur</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>
<?php if (!$approvalSchemaReady || !$practiceSchemaReady): ?><div class="admin-migration-notice"><strong>Peninjauan praktik kode belum aktif</strong><p>Di phpMyAdmin, pilih database <code>codenexa_db</code>, lalu jalankan migrasi persetujuan progres dan impor <code>database/migrate_practice_code.sql</code>.</p></div><?php endif; ?>
<section class="admin-intro"><div><div class="eyebrow">PUSAT KONTROL</div><h2>Ringkasan CodeMif</h2><p>Kelola akun pengguna, kursus, dan hasil praktik kode.</p></div><span class="admin-role">Administrator</span></section>
<div class="admin-stats"><article><span>Total pengguna</span><strong><?= $adminStats['users'] ?></strong><small><?= $adminStats['active_users'] ?> akun aktif</small></article><article><span>Total kursus</span><strong><?= $adminStats['courses'] ?></strong><small><?= $adminStats['active_courses'] ?> kursus aktif</small></article><article><span>Pendaftaran</span><strong><?= $adminStats['enrollments'] ?></strong><small>Di seluruh kursus</small></article></div>
<?php if (!$learningActivitySchemaReady): ?><div class="admin-migration-notice"><strong>Pemantauan aktivitas belajar belum aktif</strong><p>Jalankan <code>database/migrate_learning_activity.sql</code> di phpMyAdmin agar materi terakhir dan waktu aktivitas tampil.</p></div><?php else: ?>
<section class="admin-section"><div class="section-heading"><div><h2>Pemantauan belajar <span class="review-count"><?= count($adminLearningActivity) ?></span></h2><p>Kursus aktif, soal terakhir yang dikerjakan, progres persetujuan, dan waktu aktivitas terakhir.</p></div></div><?php if (!$adminLearningActivity): ?><div class="admin-empty-panel">Belum ada pengguna yang sedang mengikuti kursus aktif.</div><?php else: ?><div class="admin-table-wrap"><table class="admin-table activity-table<?= ($user['role'] ?? '') === 'super_admin' ? ' activity-table-compact' : '' ?>"><thead><tr><th>Pengguna</th><th>Kursus dan modul</th><?php if (($user['role'] ?? '') !== 'super_admin'): ?><th>Soal terakhir dikerjakan</th><th>Progres</th><?php endif; ?><th>Aktivitas terakhir</th></tr></thead><tbody><?php foreach ($adminLearningActivity as $activity): ?><?php $activityTotal = (int)$activity['total_lessons']; $activityCompleted = (int)$activity['completed_lessons']; $activityPercent = $activityTotal ? (int)round($activityCompleted / $activityTotal * 100) : 0; ?><tr><td><strong><?= e($activity['full_name']) ?></strong><small>@<?= e($activity['username']) ?></small></td><td><strong><?= e($activity['course_title']) ?></strong><small><?= e($activity['module_title'] ?: 'Belum membuka materi') ?></small></td><?php if (($user['role'] ?? '') !== 'super_admin'): ?><td><?= $activity['lesson_title'] ? 'Soal ke-' . (int)$activity['current_stage'] . ' · ' . e($activity['lesson_title']) : 'Belum membuka materi' ?><?php if ((int)$activity['pending_lessons'] > 0): ?><small><?= (int)$activity['pending_lessons'] ?> pengajuan menunggu review</small><?php endif; ?></td><?php endif; ?><?php if (($user['role'] ?? '') !== 'super_admin'): ?><td><div class="activity-progress"><span><strong><?= $activityCompleted ?>/<?= $activityTotal ?></strong> materi disetujui · <?= $activityPercent ?>%</span><span class="activity-progress-track"><i style="width:<?= $activityPercent ?>%"></i></span></div></td><?php endif; ?><td><?= $activity['last_activity_at'] ? e(date('d M Y, H:i', strtotime($activity['last_activity_at']))) : 'Belum ada aktivitas' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php endif; ?>
<?php if (($user['role'] ?? '') !== 'super_admin'): ?><section class="admin-section"><div class="section-heading"><div><h2>Peninjauan praktik <span class="review-count"><?= count($adminPendingReviews) ?></span></h2><p>Periksa kode yang diketik peserta sebelum menyetujui progres.</p></div></div><?php if (!$adminPendingReviews): ?><div class="admin-empty-panel">Belum ada praktik kode yang menunggu peninjauan.</div><?php else: ?><div class="review-list"><?php foreach ($adminPendingReviews as $reviewItem): ?><article class="review-card"><div class="review-details"><div><strong>Soal ke-<?= (int)$reviewItem['lesson_number'] ?> · <?= e($reviewItem['lesson_title']) ?></strong><small><?= e($reviewItem['course_title']) ?> · <?= e($reviewItem['module_title']) ?></small></div><span class="review-student"><?= e($reviewItem['full_name']) ?> <small>@<?= e($reviewItem['username']) ?></small></span><span class="review-date"><?= e(date('d M Y, H:i', strtotime($reviewItem['submitted_at']))) ?></span><span class="review-xp">+<?= (int)$reviewItem['xp_reward'] ?> XP</span></div><?php if (!empty($reviewItem['submitted_code'])): ?><details class="review-code"><summary>Lihat kode praktik</summary><pre><code><?= e($reviewItem['submitted_code']) ?></code></pre></details><?php endif; ?><?php if ($reviewItem['evidence_image']): ?><a class="review-evidence" href="<?= e(url('submission-image', ['progress_id' => (int)$reviewItem['id']])) ?>" target="_blank" rel="noopener"><img src="<?= e(url('submission-image', ['progress_id' => (int)$reviewItem['id']])) ?>" alt="Foto tugas lama dari <?= e($reviewItem['full_name']) ?>" loading="lazy"><span>Lihat foto tugas lama ↗</span></a><?php endif; ?><form method="post" class="review-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_review_lesson"><input type="hidden" name="progress_id" value="<?= (int)$reviewItem['id'] ?>"><textarea name="review_note" maxlength="500" rows="2" aria-label="Catatan untuk <?= e($reviewItem['full_name']) ?>" placeholder="Catatan untuk peserta (opsional, maksimal 500 karakter)"></textarea><div><button class="admin-action approve" type="submit" name="decision" value="approve">Setujui</button><button class="admin-action danger" type="submit" name="decision" value="reject">Tolak</button></div></form></article><?php endforeach; ?></div><?php endif; ?></section><?php endif; ?>
<section class="admin-section"><div class="section-heading"><div><h2>Pengguna terbaru</h2><p>Maksimal 12 akun terakhir dibuat. Akun bermasalah dapat dinonaktifkan atau dihapus.</p></div></div><div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Pengguna</th><th>Email</th><th>Bergabung</th><th>Status</th><th>Aksi</th></tr></thead><tbody><?php if (!$adminUsers): ?><tr><td colspan="5" class="admin-empty">Belum ada akun pengguna.</td></tr><?php else: foreach ($adminUsers as $adminUser): ?><tr><td><strong><?= e($adminUser['full_name']) ?></strong><small>@<?= e($adminUser['username']) ?></small></td><td><?= e($adminUser['email']) ?></td><td><?= e(date('d M Y', strtotime($adminUser['created_at']))) ?></td><td><span class="admin-status <?= e($adminUser['status']) ?>"><?= $adminUser['status'] === 'active' ? 'Aktif' : 'Ditangguhkan' ?></span></td><td><div class="school-account-actions"><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_toggle_user_status"><input type="hidden" name="user_id" value="<?= (int)$adminUser['id'] ?>"><button class="admin-action <?= $adminUser['status'] === 'active' ? 'danger' : '' ?>" type="submit"><?= $adminUser['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?></button></form><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_delete_user"><input type="hidden" name="user_id" value="<?= (int)$adminUser['id'] ?>"><button class="admin-action danger" type="submit" data-confirm="Hapus akun <?= e($adminUser['full_name']) ?> secara permanen? Semua progres dan riwayat belajar akun ini juga akan dihapus.">Hapus akun</button></form></div></td></tr><?php endforeach; endif; ?></tbody></table></div></section>
<section class="admin-section"><div class="section-heading"><div><h2>Pengelolaan kursus <span class="review-count"><?= count($adminCourses) ?></span></h2><p>Pilih kursus yang tampil di katalog pengguna. Kursus tersembunyi tidak dapat diikuti atau dibuka dari tautan langsung.</p></div></div><div class="admin-table-wrap"><table class="admin-table"><thead><tr><th>Kursus</th><th>Kategori</th><th>Level</th><th>Peserta</th><th>Visibilitas untuk pengguna</th><th>Aksi</th></tr></thead><tbody><?php if (!$adminCourses): ?><tr><td colspan="6" class="admin-empty">Belum ada kursus.</td></tr><?php else: foreach ($adminCourses as $adminCourse): ?><tr><td><strong><?= e($adminCourse['title']) ?></strong></td><td><?= e($adminCourse['category_name']) ?></td><td><?= e($levelLabels[$adminCourse['level']] ?? $adminCourse['level']) ?></td><td><?= (int)$adminCourse['enrollment_count'] ?></td><td><span class="admin-status <?= $adminCourse['is_active'] ? 'active' : 'suspended' ?>"><?= $adminCourse['is_active'] ? 'Ditampilkan' : 'Disembunyikan' ?></span></td><td><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_set_course_visibility"><input type="hidden" name="course_id" value="<?= (int)$adminCourse['id'] ?>"><input type="hidden" name="is_active" value="<?= $adminCourse['is_active'] ? '0' : '1' ?>"><button class="admin-action <?= $adminCourse['is_active'] ? 'danger' : '' ?>" type="submit"><?= $adminCourse['is_active'] ? 'Sembunyikan dari user' : 'Tampilkan ke user' ?></button></form></td></tr><?php endforeach; endif; ?></tbody></table></div></section>
<?php elseif ($page === 'school-admins'): ?>
<?php if ($schoolAdminSchemaReady): ?><div class="admin-migration-notice school-admin-password-guidance"><strong>Password yang lupa dapat direset, bukan dilihat</strong><p>Password akun tersimpan dalam bentuk hash sehingga tidak dapat ditampilkan, termasuk oleh Super Admin. Untuk membantu admin yang lupa, buka <strong>Atur ulang password</strong>, tetapkan password sementara baru, lalu sampaikan secara pribadi. Admin wajib menggantinya saat login berikutnya.</p></div><?php endif; ?>
<?php if (!$schoolAdminSchemaReady): ?><div class="admin-migration-notice"><strong>Fitur admin sekolah belum aktif</strong><p>Impor <code>database/migrate_school_admins.sql</code> pada database <code>codenexa_db</code>, lalu muat ulang halaman ini.</p></div><?php else: ?>
<section class="admin-intro"><div><div class="eyebrow">KHUSUS SUPER ADMIN</div><h2>Kelola Admin Sekolah</h2><p>Tambah admin ke sekolah yang sudah ada, atau daftarkan sekolah dan akun admin baru.</p></div><span class="admin-role">Super Admin</span></section>
<section class="admin-section"><div class="section-heading"><div><h2>Tambah akun admin sekolah</h2><p>Password awal minimal 12 karakter dan wajib diganti saat admin login pertama.</p></div></div><form method="post" class="form-card school-admin-create-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_school_admin"><label>Sekolah terdaftar<select name="school_id"><option value="">Buat sekolah baru</option><?php foreach ($schoolAdminSchools as $school): ?><option value="<?= (int)$school['id'] ?>" <?= (string)($_POST['school_id'] ?? '') === (string)$school['id'] ? 'selected' : '' ?>><?= e($school['name']) ?></option><?php endforeach; ?></select><small>Pilih sekolah yang sudah ada, atau isi nama sekolah baru di bawah.</small></label><label>Nama sekolah baru<input name="school_name" minlength="2" maxlength="160" value="<?= e($_POST['school_name'] ?? '') ?>" placeholder="Contoh: SMP Negeri 1 Bandung"></label><label>Nama lengkap admin sekolah<input name="full_name" required minlength="2" maxlength="120" value="<?= e($_POST['full_name'] ?? '') ?>" placeholder="Contoh: Admin SMP Negeri 1 Bandung"></label><label>Username untuk login<input name="username" required minlength="3" maxlength="40" pattern="[A-Za-z0-9_]+" value="<?= e($_POST['username'] ?? '') ?>" placeholder="Contoh: admin_smpn1bdg"></label><label>Email admin<input type="email" name="email" required maxlength="190" value="<?= e($_POST['email'] ?? '') ?>" placeholder="admin@sekolah.sch.id"></label><label>Password awal<input type="password" name="initial_password" required minlength="12" autocomplete="new-password" placeholder="Minimal 12 karakter"></label><button class="btn btn-primary" type="submit">Tambah akun admin</button></form></section>
<section class="admin-section"><div class="section-heading"><div><h2>Daftar sekolah <span class="review-count"><?= count($schoolAdminSchools) ?></span></h2><p>Ubah nama sekolah di sini. Perubahan dan sekolah baru akan muncul otomatis di formulir pendaftaran.</p></div></div><?php if (!$schoolAdminSchools): ?><div class="admin-empty-panel">Belum ada sekolah terdaftar.</div><?php else: ?><div class="school-directory"><?php foreach ($schoolAdminSchools as $school): ?><form method="post" class="school-directory-card"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="edit_school_name"><input type="hidden" name="school_id" value="<?= (int)$school['id'] ?>"><div class="school-directory-icon" aria-hidden="true">⌂</div><div class="school-directory-info"><label for="schoolName<?= (int)$school['id'] ?>">Nama sekolah</label><input id="schoolName<?= (int)$school['id'] ?>" name="school_name" required minlength="2" maxlength="160" value="<?= e($school['name']) ?>"><small class="admin-status <?= e($school['status']) ?>"><?= $school['status'] === 'active' ? 'Aktif' : 'Nonaktif' ?></small></div><button class="admin-action" type="submit">Simpan nama</button></form><?php endforeach; ?></div><?php endif; ?></section>
<section class="admin-section"><div class="section-heading"><div><h2>Akun admin sekolah <span class="review-count"><?= count($schoolAdminAccounts) ?></span></h2><p>Maksimal 100 akun terbaru. Perbarui informasi login, reset password, ubah status, atau hapus sekolah beserta semua akun siswanya.</p></div></div><?php if (!$schoolAdminAccounts): ?><div class="admin-empty-panel">Belum ada akun admin sekolah.</div><?php else: ?><div class="admin-table-wrap"><table class="admin-table school-admin-table"><thead><tr><th>Sekolah</th><th>Data akun admin</th><th>Status akun</th><th>Akses</th></tr></thead><tbody><?php foreach ($schoolAdminAccounts as $schoolAdminAccount): ?><tr><td><strong><?= e($schoolAdminAccount['school_name']) ?></strong><small>Status sekolah: <?= $schoolAdminAccount['school_status'] === 'active' ? 'Aktif' : 'Nonaktif' ?></small></td><td><form method="post" class="school-admin-edit-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="edit_school_admin"><input type="hidden" name="user_id" value="<?= (int)$schoolAdminAccount['user_id'] ?>"><label>Nama<input name="full_name" required minlength="2" maxlength="120" value="<?= e($schoolAdminAccount['full_name']) ?>"></label><label>Username<input name="username" required minlength="3" maxlength="40" pattern="[A-Za-z0-9_]+" value="<?= e($schoolAdminAccount['username']) ?>"></label><label>Email<input type="email" name="email" required maxlength="190" value="<?= e($schoolAdminAccount['email']) ?>"></label><details><summary>Atur ulang password (opsional)</summary><div class="school-admin-password-fields"><label>Password baru<input type="password" name="new_password" minlength="12" autocomplete="new-password" placeholder="Minimal 12 karakter"></label><label>Konfirmasi password<input type="password" name="password_confirm" minlength="12" autocomplete="new-password"></label></div></details><button class="admin-action" type="submit">Simpan perubahan</button></form></td><td><span class="admin-status <?= e($schoolAdminAccount['account_status']) ?>"><?= $schoolAdminAccount['account_status'] === 'active' ? 'Aktif' : 'Nonaktif' ?></span></td><td><div class="school-account-actions"><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="set_school_admin_status"><input type="hidden" name="user_id" value="<?= (int)$schoolAdminAccount['user_id'] ?>"><input type="hidden" name="status" value="<?= $schoolAdminAccount['account_status'] === 'active' ? 'suspended' : 'active' ?>"><button class="admin-action <?= $schoolAdminAccount['account_status'] === 'active' ? 'danger' : '' ?>" type="submit"><?= $schoolAdminAccount['account_status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?></button></form><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete_school_account"><input type="hidden" name="user_id" value="<?= (int)$schoolAdminAccount['user_id'] ?>"><button class="admin-action danger" type="submit" data-confirm="Hapus permanen sekolah <?= e($schoolAdminAccount['school_name']) ?>? Semua akun Admin Sekolah dan siswa, kelas, progres, serta riwayat belajar sekolah ini ikut terhapus. Tindakan ini tidak dapat dibatalkan.">Hapus sekolah</button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php endif; ?>
<?php elseif ($page === 'school-admin'): ?>
<section class="admin-intro"><div><div class="eyebrow">ADMIN SEKOLAH</div><h2><?= e($schoolAdminSchool['name'] ?? 'Sekolah tidak terhubung') ?></h2><p>Kelola kelas, akun siswa, dan kursus yang ditampilkan untuk siswa sekolah Anda.</p></div><span class="admin-role">Admin Sekolah</span></section><?php if ($schoolAdminSubscription): $sub = $schoolAdminSubscription; $subLabel = $sub['status'] === 'trial' ? 'Masa coba gratis' : ($sub['status'] === 'active' ? 'Langganan aktif' : 'Langganan berakhir'); ?>
<section class="admin-section sub-card">
  <div class="sub-card-head">
    <div>
      <span class="sub-eyebrow">Langganan platform</span>
      <h2><?= e($subLabel) ?></h2>
      <p>Berakhir <?= e(date('d M Y', (int)$sub['ends_ts'])) ?> · <?= (int)$sub['days_left'] ?> hari lagi</p>
    </div>
    <span class="sub-badge sub-<?= e($sub['status']) ?>"><?= e($subLabel) ?></span>
  </div>
  <div class="sub-options">
    <div><small>Bulanan</small><strong>Rp <?= number_format($subscriptionPrices['monthly'], 0, ',', '.') ?></strong></div>
    <div><small>6 bulan</small><strong>Rp <?= number_format($subscriptionPrices['semester'], 0, ',', '.') ?></strong></div>
    <div><small>Tahunan</small><strong>Rp <?= number_format($subscriptionPrices['yearly'], 0, ',', '.') ?></strong></div>
  </div>
  <div class="sub-pay">
    <?php $subPay = sub_payment_info($pdo); $subHasAccount = $subPay['account_number'] !== ''; ?>
    <div class="sub-pay-grid">
      <div class="sub-bank-card">
        <div class="sub-bank-top">
          <span class="sub-bank-chip"><?= e($subPay['bank'] !== '' ? $subPay['bank'] : 'Bank') ?></span>
          <span class="sub-bank-label">Rekening tujuan</span>
        </div>
        <?php if ($subHasAccount): ?>
        <div class="sub-bank-number">
          <span><?= e($subPay['account_number']) ?></span>
          <button type="button" class="sub-copy-btn" data-copy="<?= e($subPay['account_number']) ?>" onclick="subCopy(this)">Salin</button>
        </div>
        <?php if ($subPay['account_name'] !== ''): ?><div class="sub-bank-name">a.n. <strong><?= e($subPay['account_name']) ?></strong></div><?php endif; ?>
        <?php else: ?>
        <p class="sub-bank-empty">Informasi pembayaran belum diatur. Hubungi super admin.</p>
        <?php endif; ?>
      </div>
      <div class="sub-pay-side">
        <?php if ($subPay['qr'] !== ''): ?>
        <div class="sub-qr-card">
          <img src="<?= e($baseUrl . '/' . $subPay['qr']) ?>" alt="Barcode pembayaran">
          <span>Scan untuk membayar</span>
        </div>
        <?php else: ?>
        <ol class="sub-steps">
          <li>Transfer sesuai paket ke rekening di samping.</li>
          <li>Ambil foto bukti transfer.</li>
          <li>Kirim bukti lewat form di bawah.</li>
        </ol>
        <?php endif; ?>
      </div>
    </div>
    <script>
    window.subCopy = window.subCopy || function (btn) {
      var text = btn.getAttribute('data-copy') || '';
      var done = function () {
        var old = btn.textContent;
        btn.textContent = 'Tersalin';
        btn.classList.add('is-copied');
        setTimeout(function () { btn.textContent = old; btn.classList.remove('is-copied'); }, 1600);
      };
      var fallback = function () {
        var ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); done(); } catch (err) {}
        ta.remove();
      };
      if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(done, fallback);
      } else {
        fallback();
      }
    };
    </script>
  </div>
  <p class="sub-note"><?= (int)$subscriptionStudentCount ?> siswa aktif. Harga berlaku per sekolah. Transfer manual akan diperiksa oleh Super Admin sebelum langganan diperpanjang.</p>
<div class="sub-proof">
    <div class="sub-proof-head">
      <span class="sub-eyebrow">Konfirmasi pembayaran</span>
      <h3>Kirim bukti pembayaran</h3>
      <p>Pilih paket, unggah foto bukti transfer, lalu tambahkan pesan jika perlu. Super Admin akan memeriksanya.</p>
    </div>
    <?php if (sub_pending_proof($pdo, (int)$schoolAdminSubscription['school_id'])): ?>
    <div class="sub-proof-wait">Bukti pembayaran Anda sedang diperiksa super admin. Anda akan menerima notifikasi setelah diproses.</div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" class="sub-proof-form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="sub_submit_proof">
      <div class="sub-plan-picker">
        <label class="sub-plan"><input type="radio" name="plan" value="monthly" checked><span class="sub-plan-body"><small>Bulanan</small><strong>Rp <?= number_format($subscriptionPrices['monthly'], 0, ',', '.') ?></strong></span></label>
        <label class="sub-plan"><input type="radio" name="plan" value="semester"><span class="sub-plan-body"><small>6 bulan</small><strong>Rp <?= number_format($subscriptionPrices['semester'], 0, ',', '.') ?></strong></span></label>
        <label class="sub-plan"><input type="radio" name="plan" value="yearly"><span class="sub-plan-body"><small>Tahunan</small><strong>Rp <?= number_format($subscriptionPrices['yearly'], 0, ',', '.') ?></strong></span></label>
      </div>
      <div class="sub-upload-field"><span class="sub-upload-label">Foto bukti transfer</span>
        <label class="sub-upload">
          <input type="file" name="proof" accept="image/png,image/jpeg,image/webp" onchange="var t=this.closest('.sub-upload').querySelector('[data-upload-name]');t.textContent=this.files.length?this.files[0].name:'PNG, JPG, atau WEBP · maks 4 MB';">
          <span class="sub-upload-icon"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg></span>
          <span class="sub-upload-text"><strong>Pilih foto bukti transfer</strong><small data-upload-name>PNG, JPG, atau WEBP · maks 4 MB</small></span>
        </label>
      </div>
      <label class="sub-msg-field"><span>Pesan untuk super admin (opsional)</span>
        <textarea name="message" rows="3" maxlength="500" placeholder="Contoh: sudah transfer tanggal 28 November atas nama Miftah"></textarea>
      </label>
      <button class="sub-btn-primary" type="submit">Kirim bukti pembayaran</button>
    </form>
    <?php endif; ?>
    <?php $subHistory = sub_recent_proofs($pdo, (int)$schoolAdminSubscription['school_id']); ?>
    <?php if ($subHistory): ?>
    <div class="sub-history">
      <strong>Riwayat pengiriman</strong>
      <?php foreach ($subHistory as $hist): ?>
      <div class="sub-history-row">
        <span class="sub-badge sub-status-<?= e($hist['status']) ?>"><?= e(sub_status_label($hist['status'])) ?></span>
        <span>Paket <?= e(SUB_PLAN_LABELS[$hist['plan']] ?? $hist['plan']) ?> · <?= e(date('d M Y', strtotime($hist['created_at']))) ?></span>
        <?php if (!empty($hist['review_note'])): ?><small>Catatan: <?= e($hist['review_note']) ?></small><?php endif; ?>
        <?php if ($hist['status'] !== 'pending'): ?>
        <form method="post" class="sub-hist-del">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="sub_hide_proof">
          <input type="hidden" name="proof_id" value="<?= (int)$hist['id'] ?>">
          <button type="submit" aria-label="Hapus dari riwayat" title="Hapus dari riwayat" data-confirm="Hapus entri ini dari riwayat Anda?">&times;</button>
        </form>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  </section>
<?php endif; ?>
<?php if (!$schoolAdminSchool): ?><div class="admin-migration-notice"><strong>Sekolah belum terhubung</strong><p>Hubungi Super Admin untuk memastikan akun Anda terhubung dengan sekolah yang benar.</p></div>
<?php elseif (!$schoolClassSchemaReady): ?><div class="admin-migration-notice"><strong>Pengelolaan kelas belum aktif</strong><p>Jalankan <code>database/migrate_school_classes.sql</code> pada database <code>codenexa_db</code>, lalu muat ulang halaman ini.</p></div>
<?php else: ?>
<section class="admin-section"><div class="section-heading"><div><h2>Daftar kelas <span class="review-count"><?= count($schoolAdminClasses) ?></span></h2><p>Buka daftar akun dari kelas masing-masing. Siswa yang memilih sekolah dan kelas saat mendaftar otomatis tercatat di sini.</p></div></div><form method="post" class="form-card school-class-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_school_class"><label for="className">Nama kelas</label><input id="className" name="class_name" required minlength="2" maxlength="80" placeholder="Contoh: PPLG1"><button class="btn btn-primary" type="submit">Tambah kelas</button></form><?php if (!$schoolAdminClasses): ?><div class="admin-empty-panel">Belum ada kelas. Tambahkan kelas pertama, misalnya PPLG1.</div><?php else: ?><div class="admin-table-wrap"><table class="admin-table school-class-table"><thead><tr><th>Kelas</th><th>Akun terdaftar</th><th>Status</th><th>Aksi</th></tr></thead><tbody><?php foreach ($schoolAdminClasses as $class): ?><?php $classIdForCounts = (int)$class['id']; $classStudents = $schoolAdminClassStudents[$classIdForCounts] ?? []; $gradeCounts = $schoolAdminClassGradeCounts[$classIdForCounts] ?? ['X' => 0, 'XI' => 0, 'XII' => 0]; ?><tr><td><strong><?= e($class['name']) ?></strong></td><td><a class="school-class-account-link" href="<?= e(url('school-class', ['class_id' => $classIdForCounts])) ?>">Lihat akun <span><?= count($classStudents) ?></span></a><?php if ($studentGradeSchemaReady): ?><div class="school-grade-counts"><?php foreach (['X', 'XI', 'XII'] as $gradeLabel): ?><span><?= e($gradeLabel) ?>: <?= (int)$gradeCounts[$gradeLabel] ?></span><?php endforeach; ?></div><?php endif; ?></td><td><span class="admin-status <?= $class['status'] === 'active' ? 'active' : 'suspended' ?>"><?= $class['status'] === 'active' ? 'Aktif' : 'Nonaktif' ?></span></td><td><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="toggle_school_class_status"><input type="hidden" name="class_id" value="<?= $classIdForCounts ?>"><button class="admin-action <?= $class['status'] === 'active' ? 'danger' : '' ?>" type="submit"><?= $class['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?></button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php endif; ?>
<?php if ($schoolAdminSchool && !$schoolStudentPromotionSchemaReady): ?>
<div class="admin-migration-notice"><strong>Fitur kenaikan kelas belum aktif</strong><p>Pastikan migrasi sekolah, kelas, dan tingkat siswa sudah dijalankan. Lalu jalankan <code>database/migrate_school_promotions.sql</code> pada database <code>codenexa_db</code> dan muat ulang halaman ini.</p></div>
<?php elseif ($schoolAdminSchool): ?>
<section class="admin-section">
  <div class="section-heading">
    <div><h2>Kenaikan kelas tahunan</h2><p>Proses seluruh siswa sekolah sekaligus. Setiap akun dan progres belajar tetap dipertahankan.</p></div>
  </div>
  <div class="school-promotion-summary">
    <div><strong><?= (int)$schoolAdminPromotionCounts['X'] ?></strong><span>Kelas X → XI</span></div>
    <div><strong><?= (int)$schoolAdminPromotionCounts['XI'] ?></strong><span>Kelas XI → XII</span></div>
    <div><strong><?= (int)$schoolAdminPromotionCounts['XII'] ?></strong><span>Kelas XII → alumni</span></div>
  </div>
  <form method="post" class="school-promotion-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="school_promote_students">
    <label for="schoolAcademicYear">Tahun ajaran</label>
    <input id="schoolAcademicYear" name="academic_year" required maxlength="9" pattern="[0-9]{4}/[0-9]{4}" placeholder="Contoh: 2026/2027">
    <small>Pastikan setiap akun siswa sudah memiliki kelas dan tingkat yang valid. Proses dibatalkan jika masih ada data siswa yang belum lengkap; setiap sekolah hanya dapat memproses tahun ajaran yang sama satu kali.</small>
    <button class="btn btn-primary" type="submit" <?= $schoolAdminPromotionCounts['X'] + $schoolAdminPromotionCounts['XI'] + $schoolAdminPromotionCounts['XII'] === 0 ? 'disabled' : '' ?> data-confirm="Proses kenaikan untuk tahun ajaran ini? Kelas X naik ke XI, XI naik ke XII, dan XII menjadi alumni. Proses tidak dapat diulang untuk tahun ajaran yang sama.">Proses kenaikan kelas</button>
  </form>
  <?php if ($schoolAdminPromotionRuns): ?>
  <div class="admin-table-wrap school-promotion-history">
    <table class="admin-table">
      <thead><tr><th>Tahun ajaran</th><th>X → XI</th><th>XI → XII</th><th>Lulus</th><th>Diproses</th></tr></thead>
      <tbody><?php foreach ($schoolAdminPromotionRuns as $promotionRun): ?>
        <tr>
          <td><strong><?= e($promotionRun['academic_year']) ?></strong></td>
          <td><?= (int)$promotionRun['x_promoted_count'] ?></td>
          <td><?= (int)$promotionRun['xi_promoted_count'] ?></td>
          <td><?= (int)$promotionRun['xii_graduated_count'] ?></td>
          <td><?= e(date('d M Y H:i', strtotime($promotionRun['created_at']))) ?></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($schoolAdminSchool && !$schoolCourseVisibilityReady): ?><div class="admin-migration-notice"><strong>Pengaturan tampilan kursus belum aktif</strong><p>Jalankan <code>database/migrate_school_course_visibility.sql</code> di database <code>codenexa_db</code>, lalu muat ulang Panel Admin Sekolah.</p></div>
<?php elseif ($schoolAdminSchool): ?>
<section class="admin-section"><div class="section-heading"><div><h2>Pengaturan kursus untuk siswa <span class="review-count"><?= count($schoolAdminCourses) ?></span></h2><p>Pilih kursus yang muncul untuk siswa di sekolah Anda. Pengaturan ini tidak mengubah tampilan kursus di sekolah lain.</p></div><?php if (($schoolAdminLockableTotal ?? 0) > 0): ?><div class="school-unlock-actions"><?php if ($schoolAdminUnlockedTotal < $schoolAdminLockableTotal): ?><form method="post" class="school-approve-all-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="school_unlock_all_courses"><button class="admin-action approve" type="submit" data-confirm="Buka semua modul yang terkunci untuk siswa di sekolah Anda?">Buka semua modul terkunci</button></form><?php endif; ?><?php if ($schoolAdminUnlockedTotal > 0): ?><form method="post" class="school-approve-all-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="school_lock_all_courses"><button class="admin-action" type="submit" data-confirm="Kembalikan urutan prasyarat modul untuk siswa di sekolah Anda?">Kunci ulang modul</button></form><?php endif; ?></div><?php endif; ?></div><?php if (!$schoolAdminCourses): ?><div class="admin-empty-panel">Belum ada kursus yang tersedia untuk diatur.</div><?php else: ?><div class="admin-table-wrap"><table class="admin-table school-course-table"><thead><tr><th>Kursus</th><th>Kategori</th><th>Level</th><th>Visibilitas</th><th>Aksi</th></tr></thead><tbody><?php foreach ($schoolAdminCourses as $schoolCourse): ?><tr><td><strong><?= e($schoolCourse['title']) ?></strong><small><?= (int)$schoolCourse['enrollment_count'] ?> siswa terdaftar</small></td><td><?= e($schoolCourse['category_name']) ?></td><td><?= e($levelLabels[$schoolCourse['level']] ?? $schoolCourse['level']) ?></td><td><?php if (!(bool)$schoolCourse['is_active']): ?><span class="admin-status suspended">Dinonaktifkan Super Admin</span><?php else: ?><span class="admin-status <?= (bool)$schoolCourse['school_visible'] ? 'active' : 'suspended' ?>"><?= (bool)$schoolCourse['school_visible'] ? 'Ditampilkan' : 'Disembunyikan' ?></span><?php endif; ?></td><td><?php if (!(bool)$schoolCourse['is_active']): ?><span class="school-review-unavailable">Hubungi Super Admin untuk mengaktifkan</span><?php else: ?><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="school_set_course_visibility"><input type="hidden" name="course_id" value="<?= (int)$schoolCourse['id'] ?>"><input type="hidden" name="is_visible" value="<?= (bool)$schoolCourse['school_visible'] ? '0' : '1' ?>"><button class="admin-action <?= (bool)$schoolCourse['school_visible'] ? 'danger' : '' ?>" type="submit"><?= (bool)$schoolCourse['school_visible'] ? 'Sembunyikan dari siswa' : 'Tampilkan ke siswa' ?></button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php endif; ?>
<?php elseif ($page === 'school-class'): ?>
<?php if (!$schoolAdminSchool): ?><div class="admin-migration-notice"><strong>Sekolah belum terhubung</strong><p>Hubungi Super Admin untuk memastikan akun Anda terhubung dengan sekolah yang benar.</p></div>
<?php elseif (!$schoolClassSchemaReady): ?><div class="admin-migration-notice"><strong>Pengelolaan kelas belum aktif</strong><p>Jalankan <code>database/migrate_school_classes.sql</code> pada database <code>codenexa_db</code>, lalu muat ulang halaman ini.</p></div>
<?php else: ?>
<section class="admin-intro"><div><div class="eyebrow">DAFTAR AKUN KELAS</div><h2><?= e($schoolAdminSelectedClass['name']) ?></h2><p><?= e($schoolAdminSchool['name']) ?> · Akun siswa yang terdaftar dan alumni dari kelas ini.</p></div><span class="admin-role"><?= $schoolAdminClassDisplayCount ?> akun</span></section>
<div class="school-class-page-actions"><a class="btn btn-secondary" href="<?= e(url('school-admin')) ?>">← Kembali ke daftar kelas</a></div>
<section class="admin-section">
<div class="section-heading"><div><h2><?= $schoolAdminGradeFilter === 'alumni' ? 'Alumni' : 'Akun terdaftar' ?> <span class="review-count"><?= $schoolAdminClassDisplayCount ?></span></h2><p>Angkatan ditentukan dari tahun akun CodeMif dibuat.</p></div></div>
<?php if ($studentGradeSchemaReady): ?>
<nav class="school-grade-filters" aria-label="Filter tingkat kelas">
<a class="<?= $schoolAdminGradeFilter === '' ? 'selected' : '' ?>" href="<?= e(url('school-class', ['class_id' => (int)$schoolAdminSelectedClass['id']])) ?>">Semua <span><?= $schoolAdminClassTotal ?></span></a>
<?php foreach (['X', 'XI', 'XII'] as $gradeLabel): ?><a class="<?= $schoolAdminGradeFilter === $gradeLabel ? 'selected' : '' ?>" href="<?= e(url('school-class', ['class_id' => (int)$schoolAdminSelectedClass['id'], 'grade' => $gradeLabel])) ?>"><?= e($gradeLabel) ?> <span><?= (int)$schoolAdminGradeCounts[$gradeLabel] ?></span></a><?php endforeach; ?>
<?php if ($schoolStudentPromotionSchemaReady): ?><a class="<?= $schoolAdminGradeFilter === 'alumni' ? 'selected' : '' ?>" href="<?= e(url('school-class', ['class_id' => (int)$schoolAdminSelectedClass['id'], 'grade' => 'alumni'])) ?>">Alumni <span><?= (int)$schoolAdminGradeCounts['alumni'] ?></span></a><?php endif; ?>
</nav>
<?php endif; ?>
<?php if ($schoolAdminGradeFilter === 'alumni'): ?>
  <?php if (!$schoolAdminAlumniAccounts): ?><div class="admin-empty-panel">Belum ada alumni dari kelas ini.</div><?php else: ?>
  <div class="admin-table-wrap">
    <table class="admin-table school-alumni-table">
      <thead><tr><th>Nama siswa</th><th>Akun</th><th>Angkatan</th><th>Tahun ajaran proses</th><th>Status akun</th><th>Aksi</th></tr></thead>
      <tbody><?php foreach ($schoolAdminAlumniAccounts as $alumni): ?>
        <tr>
          <td><strong><?= e($alumni['full_name']) ?></strong></td>
          <td>@<?= e($alumni['username']) ?></td>
          <td><?= e((string)$alumni['cohort_year']) ?></td>
          <td><?= e($alumni['graduation_year']) ?></td>
          <td><span class="admin-status <?= $alumni['status'] === 'active' ? 'active' : 'suspended' ?>"><?= $alumni['status'] === 'active' ? 'Aktif' : 'Ditangguhkan' ?></span></td>
          <td><div class="school-account-actions">
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="admin_toggle_user_status">
              <input type="hidden" name="student_group" value="alumni">
              <input type="hidden" name="class_id" value="<?= (int)$schoolAdminSelectedClass['id'] ?>">
              <input type="hidden" name="user_id" value="<?= (int)$alumni['id'] ?>">
              <button class="admin-action <?= $alumni['status'] === 'active' ? 'danger' : '' ?>" type="submit" data-confirm="<?= $alumni['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?> akun alumni <?= e($alumni['full_name']) ?>?"><?= $alumni['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?></button>
            </form>
            <form method="post">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="admin_delete_user">
              <input type="hidden" name="student_group" value="alumni">
              <input type="hidden" name="class_id" value="<?= (int)$schoolAdminSelectedClass['id'] ?>">
              <input type="hidden" name="user_id" value="<?= (int)$alumni['id'] ?>">
              <button class="admin-action danger" type="submit" data-confirm="Hapus akun alumni <?= e($alumni['full_name']) ?> secara permanen? Progres dan riwayat belajar akun ini juga akan dihapus.">Hapus</button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table>
  </div>
  <?php endif; ?>
<?php elseif (!$schoolAdminClassAccounts): ?><div class="admin-empty-panel"><?= $schoolAdminGradeFilter !== '' ? 'Tidak ada akun siswa pada tingkat yang dipilih.' : 'Belum ada akun yang terdaftar di kelas ini.' ?></div><?php else: ?>
<div class="school-chat-list" role="list">
<?php foreach ($schoolAdminClassAccounts as $student): ?>
<article class="school-chat-row" role="link" tabindex="0" onclick="window.location.href='<?= e(url('school-student', ['user_id' => (int)$student['id']])) ?>'" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();window.location.href='<?= e(url('school-student', ['user_id' => (int)$student['id']])) ?>'}">
<a class="school-chat-avatar-link" href="<?= e(url('school-student', ['user_id' => (int)$student['id']])) ?>" aria-label="Buka hasil praktik <?= e($student['full_name']) ?>">
<div class="school-chat-avatar" aria-label="Foto profil <?= e($student['full_name']) ?>">
<span class="school-chat-avatar-fallback"><?= e(mb_strtoupper(mb_substr($student['full_name'], 0, 1))) ?></span><?php if (!empty($student['avatar'])): ?><img src="<?= e(url('profile-image', ['user_id' => (int)$student['id']])) ?>" alt="<?= e($student['full_name']) ?>" loading="lazy" onerror="this.style.display='none'"><?php endif; ?>
</div>
<?php if ($schoolReviewSchemaReady && (int)$student['pending_review_count'] > 0): ?><span class="school-chat-unread" aria-label="<?= (int)$student['pending_review_count'] ?> pesan menunggu"><?= (int)$student['pending_review_count'] ?></span><?php endif; ?>
</a>
<div class="school-chat-main">
<a class="school-chat-name" href="<?= e(url('school-student', ['user_id' => (int)$student['id']])) ?>"><strong><?= e($student['full_name']) ?></strong></a>
<small>@<?= e($student['username']) ?> · <?= e($student['grade_level'] ?: '—') ?> · Angkatan <?= e((string)$student['cohort_year']) ?></small>
<?php if ($schoolReviewSchemaReady): ?><a class="school-chat-preview" href="<?= e(url('school-student', ['user_id' => (int)$student['id']])) ?>"><span><?= (int)$student['submission_count'] ?> hasil</span><?php if ((int)$student['pending_review_count'] > 0): ?><b><?= (int)$student['pending_review_count'] ?> menunggu</b><?php endif; ?></a><?php else: ?><span class="school-review-unavailable">Peninjauan belum aktif</span><?php endif; ?>
</div>
<div class="school-chat-account-actions" onclick="event.stopPropagation()">
<form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_toggle_user_status"><input type="hidden" name="user_id" value="<?= (int)$student['id'] ?>"><input type="hidden" name="class_id" value="<?= (int)$schoolAdminSelectedClass['id'] ?>"><button class="admin-action <?= $student['status'] === 'active' ? 'danger' : '' ?>" type="submit" data-confirm="<?= $student['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?> akun <?= e($student['full_name']) ?>?"><?= $student['status'] === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?></button></form>
<form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_delete_user"><input type="hidden" name="user_id" value="<?= (int)$student['id'] ?>"><input type="hidden" name="class_id" value="<?= (int)$schoolAdminSelectedClass['id'] ?>"><button class="admin-action danger" type="submit" data-confirm="Hapus akun <?= e($student['full_name']) ?> secara permanen? Semua progres dan riwayat belajar akun ini akan dihapus.">Hapus akun</button></form>
</div>
</article>
<?php endforeach; ?>
</div><?php endif; ?></section>
<?php endif; ?>
<?php elseif ($page === 'school-student'): ?>
<?php if (!$schoolAdminSchool || !$schoolAdminSelectedStudent): ?><div class="admin-migration-notice"><strong>Akun siswa tidak ditemukan</strong><p>Akun tersebut tidak terhubung dengan sekolah Anda.</p></div>
<?php elseif (!$schoolReviewSchemaReady): ?><div class="admin-migration-notice"><strong>Peninjauan hasil belum aktif</strong><p>Jalankan <code>database/migrate_lesson_approval.sql</code> dan <code>database/migrate_practice_code.sql</code> pada database <code>codenexa_db</code>.</p></div>
<?php else: ?>
<section class="admin-intro"><div><div class="eyebrow">HASIL PRAKTIK SISWA</div><h2><?= e($schoolAdminSelectedStudent['full_name']) ?></h2><p>@<?= e($schoolAdminSelectedStudent['username']) ?> · <?= e($schoolAdminSelectedStudent['class_name']) ?> · Tingkat <?= e($schoolAdminSelectedStudent['grade_level'] ?: 'belum dipilih') ?></p></div><span class="admin-role"><?= count($schoolAdminStudentSubmissions) ?> hasil</span></section>
<div class="school-class-page-actions"><a class="btn btn-secondary" href="<?= e(url('school-class', ['class_id' => (int)$schoolAdminSelectedStudent['class_id']])) ?>">← Kembali ke akun kelas</a></div>
<section class="admin-section"><div class="section-heading"><div><h2>Riwayat hasil praktik <span class="review-count"><?= count($schoolAdminStudentSubmissions) ?></span></h2><p>Hanya kiriman dari akun siswa ini yang ditampilkan. Tinjau setiap kiriman secara terpisah.</p></div><?php $pendingSubmissionCount = count(array_filter($schoolAdminStudentSubmissions, static fn($item) => $item['status'] === 'pending')); ?><?php if ($pendingSubmissionCount > 0): ?><form method="post" class="school-approve-all-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_approve_all_lessons"><input type="hidden" name="student_id" value="<?= (int)$schoolAdminSelectedStudent['id'] ?>"><button class="admin-action approve" type="submit" data-confirm="Setujui sekaligus <?= (int)$pendingSubmissionCount ?> pengajuan yang menunggu review?">Setujui semua (<?= (int)$pendingSubmissionCount ?>)</button></form><?php endif; ?></div><?php if (!$schoolAdminStudentSubmissions): ?><div class="admin-empty-panel">Siswa ini belum mengirim hasil praktik.</div><?php else: ?><div class="review-list"><?php foreach ($schoolAdminStudentSubmissions as $submission): ?><article class="review-card school-student-submission"><div class="review-details"><div><strong>Soal ke-<?= (int)$submission['lesson_number'] ?> · <?= e($submission['lesson_title']) ?></strong><small><?= e($submission['course_title']) ?> · <?= e($submission['module_title']) ?></small></div><span class="admin-status <?= e($submission['status'] === 'completed' ? 'active' : ($submission['status'] === 'pending' ? 'pending' : 'suspended')) ?>"><?= $submission['status'] === 'completed' ? 'Disetujui' : ($submission['status'] === 'pending' ? 'Menunggu review' : 'Perlu diperbaiki') ?></span><time class="review-date"><?= e(date('d M Y, H:i', strtotime($submission['submitted_at']))) ?></time></div><details class="review-code"><summary>Lihat kode praktik</summary><pre><code><?= e($submission['submitted_code']) ?></code></pre></details><?php if ($submission['status'] === 'rejected' && $submission['review_note']): ?><p class="school-student-review-note"><strong>Catatan sebelumnya:</strong> <?= e($submission['review_note']) ?></p><?php endif; ?><?php if ($submission['status'] === 'pending'): ?><form method="post" class="review-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="admin_review_lesson"><input type="hidden" name="progress_id" value="<?= (int)$submission['progress_id'] ?>"><input type="hidden" name="student_id" value="<?= (int)$schoolAdminSelectedStudent['id'] ?>"><textarea name="review_note" maxlength="500" rows="2" aria-label="Catatan untuk <?= e($schoolAdminSelectedStudent['full_name']) ?>" placeholder="Catatan untuk siswa (opsional, maksimal 500 karakter)"></textarea><div><button class="admin-action approve" type="submit" name="decision" value="approve">Setujui</button><button class="admin-action danger" type="submit" name="decision" value="reject">Minta perbaikan</button></div></form><?php elseif ($submission['status'] === 'completed' && $submission['reviewed_at']): ?><p class="school-student-review-note">Disetujui pada <?= e(date('d M Y, H:i', strtotime($submission['reviewed_at']))) ?>.</p><?php endif; ?></article><?php endforeach; ?></div><?php endif; ?></section>
<?php endif; ?>
<?php elseif ($page === 'change-password'): ?>
<section class="form-card"><div class="section-heading"><div><h2>Ganti password awal</h2><p>Buat password baru sebelum melanjutkan ke CodeMif.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_initial_password"><label>Password lama / password awal<input type="password" name="current_password" required autocomplete="current-password" placeholder="Masukkan password awal yang masih digunakan"></label><label>Password baru<input type="password" name="new_password" required minlength="12" autocomplete="new-password"></label><label>Konfirmasi password baru<input type="password" name="password_confirm" required minlength="12" autocomplete="new-password"></label><button class="btn btn-primary" type="submit">Simpan password baru</button></form></section>
<?php elseif ($page === 'certificate'): ?>
<?php $certificateMonths = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember']; $certificateDate = strtotime($certificate['completed_at']); ?>
<div class="certificate-toolbar"><a class="btn btn-secondary" href="<?= e(url('dashboard')) ?>">← Kembali ke dashboard</a><button class="btn btn-primary" type="button" onclick="window.print()">Cetak / Simpan PDF</button></div>
<article class="cert-sheet" aria-label="Sertifikat penyelesaian kursus">
  <svg class="cert-bg" viewBox="0 0 1000 707" preserveAspectRatio="none" aria-hidden="true" focusable="false">
    <defs>
      <linearGradient id="certNavy" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#0b2544"/><stop offset="1" stop-color="#1f4f82"/></linearGradient>
      <linearGradient id="certGold" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#b98222"/><stop offset=".5" stop-color="#f6d874"/><stop offset="1" stop-color="#c58c2b"/></linearGradient>
    </defs>
    <rect width="1000" height="707" fill="#ffffff"/>
    <path d="M0 0H1000V240C820 250 660 270 520 300C360 330 150 470 0 585Z" fill="url(#certNavy)"/>

    <rect x="150" y="430" width="140" height="277" fill="url(#certNavy)"/>
    <rect x="162" y="430" width="2.5" height="277" fill="#d9a92e"/>
    <rect x="275" y="430" width="2.5" height="277" fill="#d9a92e"/>
    <path d="M168 480L206 480L206 700L187 682L168 700Z" fill="url(#certGold)"/>
    <path d="M234 480L272 480L272 700L253 682L234 700Z" fill="url(#certGold)"/>
  </svg>
  <div class="cert-corner" aria-hidden="true"><span></span></div>
  <div class="cert-medal" aria-hidden="true"><div class="cert-medal-inner"><span>&lt;/&gt;</span><small>CodeMif</small></div></div>
  <div class="cert-title"><span class="cert-title-main">SERTIFIKAT</span><span class="cert-title-sub">PENYELESAIAN KURSUS</span></div>
  <div class="cert-body">
    <p class="cert-intro">Dengan bangga diberikan kepada</p>
    <h3 class="cert-recipient"><?= e($certificate['full_name']) ?></h3>
    <div class="cert-rule"></div>
    <p class="cert-description">Telah menyelesaikan seluruh materi pembelajaran pada kursus</p>
    <h4 class="cert-course"><?= e($certificate['course_title']) ?></h4>
  </div>
  <div class="cert-date"><div class="cert-sign-top"><strong><?= e(date('j', $certificateDate) . ' ' . $certificateMonths[(int)date('n', $certificateDate)] . ' ' . date('Y', $certificateDate)) ?></strong></div><span class="cert-line"></span><small>Tanggal Penyelesaian</small></div>
  <div class="cert-seal" aria-hidden="true"><span>&#10022;</span><small>Terverifikasi</small></div>
  <div class="cert-sign"><div class="cert-sign-top"><span class="cert-sign-script">CodeMif</span></div><span class="cert-line"></span><strong>CodeMif</strong><small>Penyelenggara Kursus</small></div>
  <div class="cert-id">SERTIFIKAT CM-<?= e(str_pad((string)$certificate['enrollment_id'], 6, '0', STR_PAD_LEFT)) ?></div>
</article>
<?php elseif ($page === 'dashboard'): ?>
<section class="welcome"><div><div class="eyebrow light">SELAMAT DATANG KEMBALI</div><h2>Terus berkembang, <?= e(explode(' ', $user['full_name'])[0]) ?>.</h2><p>Belajar sedikit setiap hari adalah langkah besar menuju masa depanmu.</p><a class="btn btn-light" href="<?= e(url('courses')) ?>">Temukan kursus <span>→</span></a></div><div class="welcome-art" aria-hidden="true"><div class="orbit orbit-one"></div><div class="orbit orbit-two"></div><div class="code-symbol">{ }</div><div class="spark">✦</div></div></section>
<div class="section-heading"><div><h2>Ringkasan belajar</h2><p>Perjalanan coding kamu sejauh ini.</p></div></div>
<div class="stats-grid"><article class="stat-card"><div class="stat-icon purple">▤</div><span>Kursus diikuti</span><strong><?= $stats['enrolled'] ?></strong><small>Total kursus yang kamu mulai</small></article><article class="stat-card"><div class="stat-icon green">✓</div><span>Kursus selesai</span><strong><?= $stats['completed'] ?></strong><small>Terus tingkatkan progresmu</small></article><article class="stat-card"><div class="stat-icon orange">⌘</div><span>Materi selesai</span><strong><?= $stats['lessons'] ?></strong><small>Pelajaran yang dituntaskan</small></article></div>
<section class="certificate-list-section" id="certificates"><div class="section-heading"><div><h2>Sertifikat saya</h2><p>Klaim dan cetak sertifikat dari kursus yang sudah kamu selesaikan.</p></div></div><?php if (!$dashboardCertificates): ?><div class="certificate-empty">Selesaikan semua materi kursus untuk mendapatkan sertifikat pertamamu.</div><?php else: ?><div class="certificate-list"><?php foreach ($dashboardCertificates as $completedCourse): ?><article class="certificate-list-card"><span class="certificate-list-icon" aria-hidden="true">✓</span><div><strong><?= e($completedCourse['title']) ?></strong><small>Selesai <?= e(date('d M Y', strtotime($completedCourse['completed_at']))) ?></small></div><a class="btn btn-certificate" href="<?= e(url('certificate', ['course_id' => (int)$completedCourse['id']])) ?>">Klaim sertifikat</a></article><?php endforeach; ?></div><?php endif; ?></section>
<div class="section-heading"><div><h2>Lanjutkan belajar</h2><p>Kursus yang sudah kamu ikuti.</p></div><a class="text-link" href="<?= e(url('courses')) ?>">Lihat semua →</a></div>
<?php if (!$courses): ?><div class="empty-state"><div class="empty-icon">✦</div><h3>Mulai perjalanan codingmu</h3><p>Kamu belum mengikuti kursus. Pilih kursus pertama dan mulai belajar hari ini.</p><a class="btn btn-primary" href="<?= e(url('courses')) ?>">Jelajahi kursus</a></div>
<?php else: ?><div class="course-grid"><?php foreach ($courses as $course): ?><?php $artKey = course_art_key($course); ?><article class="course-card<?= $course['enrollment_status'] === 'completed' ? ' is-completed' : '' ?>"><div class="course-visual course-art-<?= e($artKey) ?>"><img class="course-art" src="<?= e($baseUrl) ?>/assets/images/courses/<?= e($artKey) ?>.svg" alt="Ilustrasi <?= e($course['title']) ?>" loading="eager" decoding="async"><span class="course-tag"><?= e($course['category_name']) ?></span><?php if ($course['enrollment_status'] === 'completed'): ?><span class="course-completed-badge" aria-label="Kursus selesai"><span aria-hidden="true">✓</span> Selesai</span><?php endif; ?></div><div class="course-body"><div class="course-meta"><span><?= e($levelLabels[$course['level']] ?? $course['level']) ?></span><span>◷ <?= (int)$course['estimated_minutes'] ?> menit</span></div><h3><?= e($course['title']) ?></h3><p><?= e(mb_strimwidth($course['description'],0,120,'…')) ?></p><span class="pill"><?= $course['enrollment_status']==='completed'?'✓ Selesai':'Sedang dipelajari' ?></span><?php if ($course['enrollment_status'] === 'completed'): ?><a class="btn btn-certificate" href="<?= e(url('certificate', ['course_id' => (int)$course['id']])) ?>">Lihat sertifikat</a><?php endif; ?></div></article><?php endforeach; ?></div><?php endif; ?>

<?php elseif ($page === 'courses'): ?>
<div class="page-intro"><div><h2>Temukan kursus favoritmu</h2><p>Bangun kemampuan baru, satu materi dalam satu waktu.</p></div><span class="result-count"><?= count($courses) ?> kursus tersedia</span></div>
<?php if (!$courses): ?><div class="empty-state"><div class="empty-icon">⌘</div><h3>Belum ada kursus aktif</h3><p>Pastikan data kursus sudah diimpor ke database.</p></div><?php else: ?><div class="course-grid"><?php foreach ($courses as $course): ?><?php $artKey = course_art_key($course); $prerequisite = course_prerequisite_locked($pdo, (int)$user['id'], (string)$course['slug']); ?><article class="course-card<?= $course['enrollment_status'] === 'completed' ? ' is-completed' : '' ?><?= $prerequisite !== null ? ' is-locked' : '' ?>"><div class="course-visual course-art-<?= e($artKey) ?>"><img class="course-art" src="<?= e($baseUrl) ?>/assets/images/courses/<?= e($artKey) ?>.svg" alt="Ilustrasi <?= e($course['title']) ?>" loading="eager" decoding="async"><span class="course-tag"><?= e($course['category_name']) ?></span><?php if ($course['enrollment_status'] === 'completed'): ?><span class="course-completed-badge" aria-label="Kursus selesai"><span aria-hidden="true">✓</span> Selesai</span><?php endif; ?><?php if ($prerequisite !== null): ?><svg class="course-lock-overlay" viewBox="0 0 320 156" role="img" aria-label="Kursus terkunci" preserveAspectRatio="xMidYMid slice" style="position:absolute;z-index:7;inset:0;width:100%;height:100%;overflow:hidden;pointer-events:none"><defs><linearGradient id="steel3" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#edf4f5"/><stop offset=".22" stop-color="#96a9ad"/><stop offset=".48" stop-color="#52686d"/><stop offset=".75" stop-color="#cbd8da"/><stop offset="1" stop-color="#40575c"/></linearGradient><radialGradient id="lock3"><stop offset="0" stop-color="#dce6e8"/><stop offset=".55" stop-color="#839a9e"/><stop offset="1" stop-color="#344b50"/></radialGradient><filter id="shadow3" x="-40%" y="-40%" width="180%" height="180%"><feDropShadow dx="0" dy="3" stdDeviation="2.3" flood-color="#09191d" flood-opacity=".75"/></filter><g id="link3"><rect x="-12" y="-7" width="24" height="14" rx="7" fill="#263b40"/><rect x="-12" y="-7" width="24" height="14" rx="7" fill="none" stroke="url(#steel3)" stroke-width="4.4"/><rect x="-7" y="-3" width="14" height="6" rx="3" fill="#dce7e8" fill-opacity=".1"/></g></defs><rect width="320" height="156" fill="#17343b" fill-opacity=".08"/><g filter="url(#shadow3)"><g transform="translate(160 78) rotate(29) translate(-160 -78)"><use href="#link3" x="8" y="78"/><use href="#link3" x="40" y="78"/><use href="#link3" x="72" y="78"/><use href="#link3" x="104" y="78"/><use href="#link3" x="136" y="78"/><use href="#link3" x="168" y="78"/><use href="#link3" x="200" y="78"/><use href="#link3" x="232" y="78"/><use href="#link3" x="264" y="78"/><use href="#link3" x="296" y="78"/><use href="#link3" x="328" y="78"/></g><g transform="translate(160 78) rotate(-29) translate(-160 -78)"><use href="#link3" x="8" y="78"/><use href="#link3" x="40" y="78"/><use href="#link3" x="72" y="78"/><use href="#link3" x="104" y="78"/><use href="#link3" x="136" y="78"/><use href="#link3" x="168" y="78"/><use href="#link3" x="200" y="78"/><use href="#link3" x="232" y="78"/><use href="#link3" x="264" y="78"/><use href="#link3" x="296" y="78"/><use href="#link3" x="328" y="78"/></g></g><g filter="url(#shadow3)"><circle cx="160" cy="78" r="31" fill="#2e464b" stroke="#d5e1e3" stroke-width="2"/><circle cx="160" cy="78" r="24" fill="url(#lock3)" stroke="#536a70" stroke-width="1.5"/><path d="M146 69V58c0-12 6-20 14-20s14 8 14 20v11" fill="none" stroke="#91a5a9" stroke-width="9" stroke-linecap="round"/><path d="M146 69V58c0-12 6-20 14-20s14 8 14 20v11" fill="none" stroke="url(#steel3)" stroke-width="6" stroke-linecap="round"/><rect x="146" y="65" width="28" height="27" rx="5" fill="#5e7479" stroke="#263d42" stroke-width="2"/><rect x="149" y="68" width="22" height="21" rx="4" fill="url(#steel3)"/><circle cx="160" cy="76" r="4" fill="#263c41"/><path d="M160 79v8" stroke="#263c41" stroke-width="4" stroke-linecap="round"/></g></svg><?php endif; ?></div><div class="course-body"><div class="course-meta"><span><?= e($levelLabels[$course['level']] ?? $course['level']) ?></span><span>◷ <?= (int)$course['estimated_minutes'] ?> menit</span></div><h3><?= e($course['title']) ?></h3><p><?= e(mb_strimwidth($course['description'],0,140,'…')) ?></p><?php if ($prerequisite !== null): ?><button class="btn btn-locked" type="button" disabled>🔒 Belum tersedia</button><?php elseif ($course['enrollment_status']): ?><div class="course-actions"><a class="btn btn-secondary" href="<?= e(url('learn', ['course_id' => (int)$course['id']])) ?>"><?= $course['enrollment_status']==='completed'?'Lihat materi':'Lanjutkan belajar' ?> <span>→</span></a><?php if ($course['enrollment_status'] === 'completed'): ?><a class="btn btn-certificate" href="<?= e(url('certificate', ['course_id' => (int)$course['id']])) ?>">Sertifikat</a><?php endif; ?></div><?php else: ?><form method="post" class="enroll-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="enroll"><input type="hidden" name="course_id" value="<?= (int)$course['id'] ?>"><button class="btn btn-primary" type="submit">Mulai belajar <span>→</span></button></form><?php endif; ?></div></article><?php endforeach; ?></div><?php endif; ?>

<?php elseif ($page === 'ai-tutor'): ?>
<section class="tutor-intro"><div class="tutor-intro-copy"><span class="tutor-kicker"><span class="tutor-kicker-dot"></span> TEMAN BELAJAR KODINGMU</span><h2>Belajar makin paham,<br><span>bareng Tutor AI.</span></h2><p>Bingung dengan materi? Tanyakan saja. Tutor akan menjelaskan dengan sederhana berdasarkan kursus yang kamu ikuti.</p><div class="tutor-benefits"><span><b>✓</b> Fokus pada materi kursus</span><span><b>✓</b> Penjelasan langkah demi langkah</span></div></div><div class="tutor-hero-art" aria-hidden="true"><div class="tutor-orbit tutor-orbit-one"></div><div class="tutor-orbit tutor-orbit-two"></div><div class="tutor-hero-code">&lt;/&gt;</div><span class="tutor-float tutor-float-one">CSS</span><span class="tutor-float tutor-float-two">{ JS }</span><span class="tutor-float tutor-float-three">PHP</span><span class="tutor-float tutor-float-four">HTML</span><span class="tutor-spark">✦</span></div></section>
<?php if (!$tutorCourses): ?><div class="empty-state"><div class="empty-icon">✦</div><h3>Ikuti kursus untuk mulai bertanya</h3><p>Tutor AI menggunakan materi dari kursus yang sudah kamu ikuti agar jawabannya tetap sesuai pelajaran.</p><a class="btn btn-primary" href="<?= e(url('courses')) ?>">Jelajahi kursus</a></div>
<?php else: ?>
<div class="tutor-course-picker"><div class="tutor-picker-label"><span class="tutor-picker-icon">⌘</span><div><strong>Ruang belajarmu</strong><small>Pilih kursus yang ingin kamu pelajari</small></div></div><form method="get" action="<?= e($baseUrl) ?>/"><input type="hidden" name="page" value="ai-tutor"><select id="tutorCourse" name="course_id" aria-label="Pilih kursus"><?php foreach ($tutorCourses as $course): ?><option value="<?= (int)$course['id'] ?>" data-course-title="<?= e($course['title']) ?>" data-enrolled="<?= $course['enrollment_status'] !== null ? 'true' : 'false' ?>" <?= (int)$tutorCourse['id'] === (int)$course['id'] ? 'selected' : '' ?>><?= e($course['title']) ?><?= $course['enrollment_status'] === null ? ' · Ikuti kursus dulu' : '' ?></option><?php endforeach; ?></select><button class="btn btn-primary" type="submit">Pilih kursus <span>→</span></button></form></div>
<?php if ($tutorCourse['enrollment_status'] === null): ?>
<section class="tutor-enroll-prompt"><span class="tutor-enroll-icon">⌘</span><div><h3>Mulai belajar <?= e($tutorCourse['title']) ?></h3><p>Ikuti kursus ini terlebih dahulu untuk membuka seluruh materi dan bertanya kepada Tutor AI.</p></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="enroll"><input type="hidden" name="course_id" value="<?= (int)$tutorCourse['id'] ?>"><button class="btn btn-primary" type="submit">Ikuti kursus <span>→</span></button></form></section>
<?php else: ?>
<section class="tutor-chat" id="tutor-chat"><div class="tutor-chat-heading"><div class="tutor-chat-identity"><span class="tutor-avatar" style="width:40px;height:40px;padding:5px;background:#e8f4e7;border-radius:13px;overflow:hidden"><svg viewBox="0 0 600 600" aria-hidden="true" style="display:block;width:100%;height:100%"><rect width="600" height="600" rx="120" fill="#EAF5E4"/><path d="M170 230h210c48 0 87 39 87 87v95c0 48-39 87-87 87H252l-82 78v-78h-13c-48 0-87-39-87-87v-95c0-48 39-87 87-87h13Z" fill="#FFF" stroke="#111827" stroke-width="28" stroke-linejoin="round"/><path d="M260 150h170c48 0 87 39 87 87v112c0 44-33 81-76 86l-1 77-74-77h-106" fill="#FFF" stroke="#111827" stroke-width="28" stroke-linejoin="round"/><path d="M138 312h258M138 380h258M138 448h258" fill="none" stroke="#111827" stroke-width="28" stroke-linecap="round"/></svg></span><span class="tutor-status-dot"></span><span class="tutor-chat-title"><strong><?= e($tutorCourse['title']) ?></strong><small><span></span> Tutor siap membantu · Jawaban dari materi kursus</small></span></div><form method="post"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="clear_course_ai"><input type="hidden" name="course_id" value="<?= (int)$tutorCourse['id'] ?>"><button class="tutor-clear" type="submit"><span>↺</span> Percakapan baru</button></form></div>
<div class="tutor-messages<?= !$tutorMessages ? ' is-empty' : '' ?>" aria-live="polite"><?php if (!$tutorMessages): ?><div class="tutor-welcome-message"><span class="tutor-message-avatar">✦</span><article class="tutor-message assistant"><strong>Tutor AI <span>· Baru saja</span></strong><p>Hai! Senang bisa menemanimu belajar. Ada materi yang terasa sulit? Ceritakan bagian yang membingungkan, kita pelajari bersama.</p></article></div><div class="tutor-suggestions"><span class="tutor-suggestion-label">MULAI DENGAN PERTANYAAN</span><div><button type="button" data-tutor-suggestion="Apa konsep dasar yang perlu saya pahami di kursus ini?"><span>✦</span> Jelaskan konsep dasarnya <b>↗</b></button><button type="button" data-tutor-suggestion="Bisa jelaskan contoh kode di materi ini langkah demi langkah?"><span>&lt;/&gt;</span> Bedah contoh kode <b>↗</b></button><button type="button" data-tutor-suggestion="Apa kesalahan umum yang perlu saya hindari pada materi ini?"><span>◎</span> Kesalahan yang umum <b>↗</b></button></div></div><?php else: foreach ($tutorMessages as $message): ?><article class="tutor-message <?= $message['role'] === 'user' ? 'user' : 'assistant' ?>"><strong><?= $message['role'] === 'user' ? 'Kamu' : 'Tutor AI' ?></strong><p><?= e($message['content']) ?></p></article><?php endforeach; endif; ?></div>
<form method="post" action="<?= e(url('ai-tutor', ['course_id' => (int)$tutorCourse['id']])) ?>" class="tutor-prompt"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="stream_course_ai"><input type="hidden" name="course_id" value="<?= (int)$tutorCourse['id'] ?>"><label class="visually-hidden" for="tutorQuestion">Pertanyaan terkait kursus</label><div class="tutor-input-wrap"><span aria-hidden="true">✎</span><textarea id="tutorQuestion" name="question" required maxlength="1200" rows="2" placeholder="Tulis pertanyaan terkait kursus..."></textarea></div><div><small><span>✦</span> Tutor menjawab topik terkait kursus · Maksimal 1.200 karakter</small><button class="btn btn-primary" type="submit"><span>Kirim pertanyaan</span> <b>↑</b></button></div></form></section>
<?php endif; ?>
<?php endif; ?>

<?php elseif ($page === 'learn'): ?>
<section class="learning-intro"><a class="learning-back" href="<?= e(url('courses')) ?>">← Jelajahi kursus</a><span class="eyebrow"><?= e($learningCourse['category_name']) ?> · <?= e($levelLabels[$learningCourse['level']] ?? $learningCourse['level']) ?></span><h2><?= e($learningCourse['title']) ?></h2><p><?= e($learningCourse['description']) ?></p><div class="learning-progress"><div><strong><?= $learningCompletedCount ?> dari <?= count($learningLessons) ?> materi disetujui</strong><span><?= $learningPendingCount ?> menunggu review</span></div><div class="learning-progress-track"><span style="width:<?= count($learningLessons) ? (int)round($learningCompletedCount / count($learningLessons) * 100) : 0 ?>%"></span></div></div><?php if ($learningCourse['enrollment_status'] === 'completed'): ?><a class="btn btn-certificate learning-certificate-link" href="<?= e(url('certificate', ['course_id' => (int)$learningCourse['id']])) ?>">🎓 Ambil sertifikat kursus</a><?php endif; ?></section>
<?php $learningStep = 0; ?><div class="learning-layout"><aside class="lesson-outline"><h2>Daftar materi · <?= count($learningLessons) ?> tahap</h2><?php foreach ($learningModules as $module): ?><section class="outline-module"><h3><?= e($module['title']) ?></h3><?php foreach ($module['lessons'] as $outlineLesson): ?><?php $learningStep++; $outlineStatus = $outlineLesson['progress_status'] ?? 'in_progress'; ?><a class="outline-lesson <?= (int)$selectedLesson['lesson_id'] === (int)$outlineLesson['lesson_id'] ? 'current' : '' ?>" href="<?= e(url('learn', ['course_id' => (int)$learningCourse['id'], 'lesson_id' => (int)$outlineLesson['lesson_id']])) ?>"><span class="outline-state <?= e($outlineStatus) ?>"><?= $outlineStatus === 'completed' ? '✓' : ($outlineStatus === 'pending' ? '…' : ($outlineStatus === 'rejected' ? '!' : '○')) ?></span><span>Tahap <?= $learningStep ?> · <?= e($outlineLesson['lesson_title']) ?></span></a><?php endforeach; ?></section><?php endforeach; ?></aside>
<article class="lesson-panel"><?php if (!$selectedLesson): ?><div class="empty-state"><h3>Materi belum tersedia</h3><p>Kursus ini belum memiliki materi aktif.</p></div><?php else: ?>
<?php $lessonStatus = $selectedLesson['progress_status'] ?? 'in_progress'; if ($lessonStatus === 'completed' && trim((string)($selectedLesson['submitted_code'] ?? '')) === '') $lessonStatus = 'in_progress'; $practiceLanguage = strtolower(trim((string)($selectedLesson['code_language'] ?: $learningCourse['language']))); $practiceCanRun = in_array($practiceLanguage, ['python', 'py', 'html', 'css', 'javascript', 'js'], true); ?>
<div class="lesson-meta"><span>Step <?= $selectedLessonIndex + 1 ?> dari <?= count($learningLessons) ?></span><span><?= (int)$selectedLesson['duration_minutes'] ?> menit · +<?= (int)$selectedLesson['xp_reward'] ?> XP</span></div><h2><?= e($selectedLesson['lesson_title']) ?></h2>
<div class="lesson-step-layout"><aside class="lesson-instructions"><span class="step-kicker">TAHAP <?= $selectedLessonIndex + 1 ?></span><h3>Instruksi</h3><div class="lesson-content"><?= lesson_text($selectedLesson['content_theory']) ?></div>
<?php if ($selectedLesson['exercise']): ?><section class="lesson-task"><h3>Latihan tahap ini</h3><p><?= lesson_text($selectedLesson['exercise']) ?></p></section><?php endif; ?><?php if ($selectedLesson['project_task']): ?><section class="lesson-task project"><h3>Tugas praktik</h3><p><?= lesson_text($selectedLesson['project_task']) ?></p></section><?php endif; ?>
<?php if ($selectedLessonIndex + 1 < count($learningLessons)): ?><a class="step-next-link" href="<?= e(url('learn', ['course_id' => (int)$learningCourse['id'], 'lesson_id' => (int)$learningLessons[$selectedLessonIndex + 1]['lesson_id']])) ?>">Lanjut ke Step <?= $selectedLessonIndex + 2 ?> →</a><?php endif; ?></aside>
<div class="lesson-workbench"><?php if ($selectedLesson['code_example']): ?><section class="lesson-code" data-no-copy><div><span><?= e(strtoupper($selectedLesson['code_language'] ?: 'CODE')) ?> · Contoh tahap <?= $selectedLessonIndex + 1 ?></span></div><pre><code><?= e($selectedLesson['code_example']) ?></code></pre><?php if ($selectedLesson['code_explanation']): ?><p><?= lesson_text($selectedLesson['code_explanation']) ?></p><?php endif; ?></section><?php endif; ?>
<div class="lesson-review-state <?= e($lessonStatus) ?>"><?php if ($lessonStatus === 'completed'): ?><strong>Progres disetujui</strong><span>XP sudah ditambahkan ke akunmu.</span><?php elseif ($lessonStatus === 'pending'): ?><strong>Menunggu persetujuan admin</strong><span>Admin sedang meninjau kode praktikmu.</span><?php elseif ($lessonStatus === 'rejected'): ?><strong>Pengajuan perlu diperbaiki</strong><span><?= e($selectedLesson['review_note'] ?: 'Pelajari kembali materi lalu ajukan ulang.') ?></span><?php endif; ?></div>
<form method="post" class="lesson-submit"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="submit_lesson"><input type="hidden" name="course_id" value="<?= (int)$learningCourse['id'] ?>"><input type="hidden" name="lesson_id" value="<?= (int)$selectedLesson['lesson_id'] ?>">
<section class="practice-workspace" data-practice-editor data-language="<?= e($practiceLanguage) ?>" data-stage="<?= (int)$selectedLessonIndex + 1 ?>"><div class="practice-heading"><div><h3>Ruang praktik kode</h3><p>Ketik kode sendiri, jalankan, lalu kirimkan kepada admin untuk ditinjau.</p></div><span><?= e(strtoupper($practiceLanguage)) ?></span></div><label class="visually-hidden" for="practiceCode">Kode praktik <?= e($practiceLanguage) ?></label><textarea id="practiceCode" name="submitted_code" maxlength="60000" required spellcheck="false" autocapitalize="off" autocomplete="off" placeholder="<?= $lessonStatus === 'pending' ? 'Kode praktik sudah dikirim kepada admin.' : ($lessonStatus === 'completed' ? 'Kode praktik sudah disetujui admin.' : 'Ketik kode latihanmu di sini...') ?>" <?= $lessonStatus === 'pending' || $lessonStatus === 'completed' ? 'disabled' : '' ?>><?= e($practiceEditorValue) ?></textarea>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/material-darker.min.css">
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/xml/xml.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/css/css.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/clike/clike.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/php/php.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/python/python.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/closebrackets.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/matchbrackets.min.js"></script>
<script>
(function () {
  var ta = document.getElementById('practiceCode');
  if (!ta || typeof CodeMirror === 'undefined') return;
  var wrap = document.querySelector('[data-practice-editor]');
  var lang = ((wrap && wrap.getAttribute('data-language')) || '').toLowerCase();
  var modes = { html: 'htmlmixed', htm: 'htmlmixed', css: 'css', javascript: 'javascript', js: 'javascript', php: 'application/x-httpd-php', python: 'python', py: 'python' };
  var cm = CodeMirror.fromTextArea(ta, {
    mode: modes[lang] || 'text/plain',
    theme: 'material-darker',
    lineNumbers: true,
    lineWrapping: true,
    indentUnit: 4,
    tabSize: 4,
    indentWithTabs: false,
    smartIndent: true,
    matchBrackets: true,
    autoCloseBrackets: true,
    readOnly: ta.disabled ? 'nocursor' : false,
    extraKeys: { Tab: 'insertSoftTab' }
  });
  cm.setSize(null, 360);
  cm.on('change', function () { cm.save(); });
})();
</script><?php if ($practiceLanguage === 'python' || $practiceLanguage === 'py'): ?><label class="practice-input-label" for="practiceInput">Nilai untuk input() <small>Opsional · satu nilai per baris</small></label><textarea id="practiceInput" data-practice-input rows="2" spellcheck="false" placeholder="Contoh: Dina&#10;18" <?= $lessonStatus === 'pending' || $lessonStatus === 'completed' ? 'disabled' : '' ?>></textarea><?php endif; ?><div class="practice-controls"><span data-practice-status aria-live="polite"><?= $practiceCanRun ? 'Kode berjalan aman di browser.' : 'Runner langsung belum tersedia untuk bahasa ini; kode tetap bisa dikirim untuk ditinjau.' ?></span></div></section>
<button <?= !empty($studentSubLocked) ? 'disabled' : '' ?> class="btn <?= $lessonStatus === 'pending' || $lessonStatus === 'completed' ? 'btn-secondary' : 'btn-primary' ?>" type="submit" <?= $lessonStatus === 'pending' || $lessonStatus === 'completed' ? 'disabled' : '' ?>><?= $lessonStatus === 'completed' ? 'Sudah disetujui' : ($lessonStatus === 'pending' ? 'Menunggu persetujuan admin' : ($lessonStatus === 'rejected' ? 'Kirim ulang kode praktik' : 'Kirim kode praktik untuk ditinjau')) ?></button></form></div></div><?php endif; ?></article></div>

<?php elseif ($page === 'profile'): ?>
<div class="profile-layout"><section class="profile-card"><div class="profile-banner"><div class="profile-avatar"><?php if (!empty($profile['avatar'])): ?><img src="<?= e(url('profile-image')) ?>" alt="Foto profil <?= e($profile['full_name']) ?>"><?php else: ?><?= e(mb_strtoupper(mb_substr($profile['full_name'],0,1))) ?><?php endif; ?><form method="post" enctype="multipart/form-data" class="profile-avatar-form"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="profile_avatar"><input type="file" name="avatar" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" hidden><button class="profile-avatar-change" type="button" aria-label="Ubah foto profil" title="Ubah foto profil">+</button></form></div></div><h2><?= e($profile['full_name']) ?></h2><p class="muted">@<?= e($profile['username']) ?></p><div class="profile-stats"><div><strong><?= (int)$profile['xp'] ?></strong><small>XP</small></div><div><strong><?= (int)$profile['level'] ?></strong><small>Level</small></div></div><p class="bio"><?= e($profile['bio'] ?: 'Belum ada bio. Ceritakan sedikit tentang dirimu!') ?></p><small class="muted">Bergabung <?= e(date('d M Y', strtotime($profile['created_at']))) ?></small></section>
<section class="form-card"><div class="section-heading"><div><h2>Pengaturan profil</h2><p>Perbarui informasi akun kamu.</p></div></div><form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="profile"><label>Nama lengkap<input name="full_name" required maxlength="120" value="<?= e($profile['full_name']) ?>"></label><label>Username<input value="<?= e($profile['username']) ?>" disabled><small>Username tidak dapat diubah dari halaman ini.</small></label><label>Email<input value="<?= e($profile['email']) ?>" disabled></label><label>Bio<textarea name="bio" maxlength="500" rows="3" placeholder="Ceritakan tentang dirimu..."><?= e($profile['bio']) ?></textarea></label><div class="form-divider"></div><h3>Ganti password <span class="muted">(opsional)</span></h3><label>Password lama<input type="password" name="current_password" minlength="1" autocomplete="current-password" placeholder="Masukkan password yang masih digunakan"></label><label>Password baru<input type="password" name="new_password" minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter"></label><label>Konfirmasi password baru<input type="password" name="password_confirm" minlength="8" autocomplete="new-password" placeholder="Ulangi password baru"></label><button class="btn btn-primary" type="submit">Simpan perubahan</button></form></section></div>
<?php endif; ?>
<footer class="footer">© <?= date('Y') ?> CodeMif <span>Belajar hari ini, bangun masa depan.</span></footer>
</div></main></div>
<?php else: ?>
<div class="auth-layout <?= $page === 'register' ? 'auth-layout-register' : '' ?>"><div class="auth-decoration"><a class="brand brand-large" href="<?= e(url('login')) ?>"><span class="brand-mark">&lt;/&gt;</span><span>Code<span>Mif</span><small>LEARN · BUILD · GROW</small></span></a><div class="auth-message"><span class="eyebrow light">YOUR NEXT CHAPTER STARTS HERE</span><h1>Ubah rasa ingin tahu menjadi <span>kemampuan nyata.</span></h1><p>Belajar coding dengan terarah, pantau progresmu, dan bangun masa depan digitalmu.</p><div class="floating-code">&lt;learn /&gt;<br><span>build();</span><br>grow();</div></div><div class="auth-foot">Belajar hari ini, bangun masa depan.</div></div><main class="auth-main"><div class="auth-form-wrap"><div class="mobile-brand"><a class="brand" href="<?= e(url('login')) ?>"><span class="brand-mark">&lt;/&gt;</span><span>Code<span>Mif</span></span></a></div>
<?php if ($flash): ?><div class="alert <?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
<?php if ($errors): ?><div class="alert error"><?php foreach ($errors as $error): ?><div><?= e($error) ?></div><?php endforeach; ?></div><?php endif; ?>
<?php if ($page === 'register'): ?>
<div class="auth-segment" role="tablist"><a href="<?= e(url('login')) ?>" data-turbo="true" role="tab" aria-selected="false">Masuk</a><span class="is-active" role="tab" aria-selected="true">Daftar</span></div><div class="form-eyebrow">MULAI PERJALANANMU</div><h2>Buat akun baru</h2><p class="auth-subtitle">Daftar gratis dan mulai belajar coding.</p>
<?php if (!$studentGradeSchemaReady): ?><div class="admin-migration-notice"><strong>Pilihan tingkat kelas belum aktif</strong><p>Jalankan <code>database/migrate_student_grade_level.sql</code> pada database <code>codenexa_db</code>, lalu muat ulang halaman pendaftaran.</p></div><?php endif; ?>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="register"><label>Nama lengkap<input name="full_name" required minlength="2" maxlength="120" autocomplete="name" value="<?= e($_POST['full_name'] ?? '') ?>" placeholder="Nama kamu"></label><label>Username<input name="username" required minlength="3" maxlength="40" pattern="[A-Za-z0-9_]+" autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>" placeholder="Contoh: miftah_dev"></label><label>Email<input type="email" name="email" required autocomplete="email" value="<?= e($_POST['email'] ?? '') ?>" placeholder="nama@email.com"></label>
<?php if ($studentGradeSchemaReady && !$schoolClassSchemaReady): ?><fieldset class="grade-level-choice"><legend>Tingkat kelas</legend><div class="grade-level-options"><?php foreach (['X', 'XI', 'XII'] as $gradeLevelOption): ?><label><input type="radio" name="grade_level" value="<?= e($gradeLevelOption) ?>" required <?= (string)($_POST['grade_level'] ?? '') === $gradeLevelOption ? 'checked' : '' ?>><span><?= e($gradeLevelOption) ?></span></label><?php endforeach; ?></div><small>Pilih tingkat kelasmu (wajib).</small></fieldset><?php endif; ?>
<?php if ($schoolClassSchemaReady): ?>
<div class="class-choice-field" data-school-class-picker data-options-url="<?= e(url('registration-options')) ?>">
  <span class="class-choice-heading"><span>Sekolah & kelas</span><span class="class-choice-optional">Wajib</span></span>
  <?php if ($studentGradeSchemaReady): ?>
  <fieldset class="grade-level-choice class-choice-grade">
    <legend>Tingkat kelas</legend>
    <div class="grade-level-options"><?php foreach (['X', 'XI', 'XII'] as $gradeLevelOption): ?><label><input type="radio" name="grade_level" value="<?= e($gradeLevelOption) ?>" required <?= (string)($_POST['grade_level'] ?? '') === $gradeLevelOption ? 'checked' : '' ?>><span><?= e($gradeLevelOption) ?></span></label><?php endforeach; ?></div>
  </fieldset>
  <?php endif; ?>
  <div class="class-choice-label"><label for="registerSchoolSelect">Sekolah</label><span class="class-select-wrap"><select id="registerSchoolSelect" name="school_id" data-school-select data-custom-select data-custom-select-label="Sekolah" required><option value="">Pilih sekolah</option><?php foreach ($registrationSchools as $school): ?><option value="<?= (int)$school['id'] ?>" data-admin-name="<?= e($school['admin_name']) ?>" <?= (string)($_POST['school_id'] ?? '') === (string)$school['id'] ? 'selected' : '' ?>><?= e($school['admin_name'] ?: $school['name']) ?></option><?php endforeach; ?></select></span></div>
  <div class="class-choice-label"><label for="registerClassSelect">Rombongan kelas</label><span class="class-select-wrap"><select id="registerClassSelect" name="class_id" data-class-select data-custom-select data-custom-select-label="Rombongan kelas" required <?= empty($_POST['school_id']) ? 'disabled' : '' ?>><option value="">Pilih rombongan kelas</option><?php foreach ($registrationClasses as $class): ?><option value="<?= (int)$class['id'] ?>" data-school-id="<?= (int)$class['school_id'] ?>" <?= (string)($_POST['class_id'] ?? '') === (string)$class['id'] ? 'selected' : '' ?>><?= e($class['name']) ?></option><?php endforeach; ?></select></span></div>
  <small>Pilih sekolah, rombongan kelas, dan tingkat kelasmu.</small>
</div>
<?php endif; ?>
<label>Password<input type="password" name="password" required minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter"></label><label>Konfirmasi password<input type="password" name="password_confirm" required minlength="8" autocomplete="new-password" placeholder="Ulangi password"></label><button class="btn btn-primary btn-full" type="submit">Buat akun <span>→</span></button></form><p class="auth-switch">Sudah punya akun? <a href="<?= e(url('login')) ?>" data-turbo="true">Masuk di sini</a></p>
<?php else: ?>
<div class="auth-terminal" aria-hidden="true"><div class="auth-terminal-dots"><span></span><span></span><span></span></div><code><span class="auth-terminal-prompt">$</span> Welcome To CodeMif<span class="auth-terminal-caret"></span></code><small class="auth-terminal-status"><span>✓</span><span data-auth-typewriter data-next-phrase="Kemajuan dimulai dari satu langkah kecil.">Belajar sedikit hari ini, berkembang setiap hari.</span></small></div><div class="auth-segment" role="tablist"><span class="is-active" role="tab" aria-selected="true">Masuk</span><a href="<?= e(url('register')) ?>" data-turbo="true" role="tab" aria-selected="false">Daftar</a></div><div class="form-eyebrow">SELAMAT DATANG KEMBALI</div><h2>Masuk ke CodeMif</h2><p class="auth-subtitle">Lanjutkan perjalanan belajarmu.</p>
<?php if ($loginLockRemaining > 0): ?>
<div class="alert error login-lock" data-lock-seconds="<?= (int)$loginLockRemaining ?>" role="status" aria-live="polite">
<strong>Login dikunci sementara</strong>
<div>Terlalu sering salah memasukkan username/email atau password. Tunggu sebelum mencoba lagi.</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var box = document.querySelector('.login-lock');
  if (!box) return;
  var out = document.querySelector('[data-lock-countdown]');
  var endAt = Date.now() + (parseInt(box.getAttribute('data-lock-seconds'), 10) || 0) * 1000;
  function fmt(s) { var m = Math.floor(s / 60), r = s % 60; return (m < 10 ? '0' : '') + m + ':' + (r < 10 ? '0' : '') + r; }
  function tick() {
    var left = Math.max(0, Math.ceil((endAt - Date.now()) / 1000));
    if (left <= 0) { window.location.href = <?= json_encode(url('login'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>; return; }
    out.textContent = fmt(left);
    setTimeout(tick, 1000);
  }
  tick();
});
</script>
</div>
<?php endif; ?>
<form method="post" class="form-stack"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="login"><label>Email atau username<input name="identity" required autocomplete="username" <?= $loginLockRemaining > 0 ? 'disabled' : '' ?> value="<?= e($_POST['identity'] ?? '') ?>" placeholder="Masukkan email atau username"></label><label>Password<input type="password" name="password" required autocomplete="current-password" <?= $loginLockRemaining > 0 ? 'disabled' : '' ?> placeholder="Masukkan password"></label><button class="btn btn-primary btn-full" type="submit" <?= $loginLockRemaining > 0 ? 'disabled' : '' ?>><?php if ($loginLockRemaining > 0): ?>Coba lagi dalam <span data-lock-countdown><?= e(sprintf('%02d:%02d', intdiv($loginLockRemaining, 60), $loginLockRemaining % 60)) ?></span><?php else: ?>Masuk <span>→</span><?php endif; ?></button></form><p class="auth-switch">Belum punya akun? <a href="<?= e(url('register')) ?>" data-turbo="true">Daftar gratis</a></p>
<?php endif; ?><p class="auth-legal">Dengan melanjutkan, kamu setuju menggunakan CodeMif untuk kegiatan belajar yang positif.</p></div></main></div>
<?php endif; ?>
<?php if ($user): ?>
<nav class="mobile-tabbar" aria-label="Menu utama">
  <span class="tabbar-pill" aria-hidden="true"></span>
  <?php if (($user['role'] ?? '') !== 'super_admin'): ?><a class="<?= $page==='dashboard'?'active':'' ?>" href="<?= e(url('dashboard')) ?>" data-turbo="true"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/></svg><span>Beranda</span></a><?php endif; ?>
  <?php if (($user['role'] ?? '') !== 'super_admin'): ?><a class="<?= $page==='courses'?'active':'' ?>" href="<?= e(url('courses')) ?>" data-turbo="true"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg><span>Kursus</span></a><?php endif; ?>
  <?php if (($user['role'] ?? '') !== 'super_admin'): ?><a class="<?= $page==='ai-tutor'?'active':'' ?>" href="<?= e(url('ai-tutor')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/></svg><span>Tutor</span></a><?php endif; ?>
  <?php if ($chatSchemaReady && in_array($user['role'], ['user','school_admin'], true)): ?><a class="<?= $page==='chat'?'active':'' ?>" href="<?= e(url('chat')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span>Chat</span></a><?php endif; ?>
  <?php if (($user['role'] ?? '') === 'school_admin'): ?><a class="<?= in_array($page, ['school-admin', 'school-class', 'school-student'], true)?'active':'' ?>" href="<?= e(url('school-admin')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg><span>Admin</span></a><?php elseif (($user['role'] ?? '') === 'super_admin'): ?><a class="<?= $page==='admin'?'active':'' ?>" href="<?= e(url('admin')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg><span>Panel</span></a><a class="<?= $page==='school-admins'?'active':'' ?>" href="<?= e(url('school-admins')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg><span>Admin</span></a><?php endif; ?>
  <a class="<?= $page==='profile'?'active':'' ?>" href="<?= e(url('profile')) ?>" data-turbo="true"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg><span>Profil</span></a>
  <a class="mobile-tabbar-logout" href="<?= e(url('logout')) ?>" data-confirm="Yakin ingin keluar?"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/><path d="M10 17l-5-5 5-5"/><line x1="5" y1="12" x2="15" y2="12"/></svg><span>Keluar</span></a>
</nav>
<script>
(function () {
  var bar = document.querySelector('.mobile-tabbar');
  if (!bar) return;
  var pill = bar.querySelector('.tabbar-pill');
  var active = bar.querySelector('a.active');
  function place(instant) {
    if (!pill || !active) return;
    if (instant) pill.style.transition = 'none';
    pill.style.width = active.offsetWidth + 'px';
    pill.style.transform = 'translateX(' + active.offsetLeft + 'px)';
    if (instant) {
      pill.offsetHeight;
      pill.style.transition = '';
    }
  }
  place(true);
  window.__csTabbarPlace = place;
  if (!window.__csTabbarBound) {
    window.__csTabbarBound = true;
    window.addEventListener('resize', function () { if (window.__csTabbarPlace) window.__csTabbarPlace(true); });
  }
})();
</script>
<script>
(function () {
  if (window.__csPrefetch) return;
  window.__csPrefetch = true;
  var done = {};
  function prefetchLink(a) {
    if (!a || !a.getAttribute) return;
    var href = a.getAttribute('href');
    if (!href || href.charAt(0) === '#' || done[href]) return;
    if (a.origin !== window.location.origin) return;
    if (href.indexOf('logout') !== -1) return;
    done[href] = true;
    var link = document.createElement('link');
    link.rel = 'prefetch';
    link.href = a.href;
    document.head.appendChild(link);
  }
  function fromEvent(e) {
    var t = e.target;
    return t && t.closest ? t.closest('.sidebar a, .mobile-tabbar a') : null;
  }
  document.addEventListener('pointerover', function (e) { prefetchLink(fromEvent(e)); }, { passive: true });
  document.addEventListener('touchstart', function (e) { prefetchLink(fromEvent(e)); }, { passive: true });
})();
</script>
<?php endif; ?>
</body></html>
