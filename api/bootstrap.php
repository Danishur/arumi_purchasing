<?php
declare(strict_types=1);

/**
 * Fungsi dasar API Arumi: konfigurasi, koneksi database, jawaban JSON,
 * token login, hash password, pembatasan percobaan login, dan pemeriksaan
 * SQL untuk jalur `query`.
 */

const ALLOWED_TABLES = [
    'customers', 'customer_contacts',
    'vendors', 'vendor_contacts', 'vendor_products', 'vendor_bank_accounts',
    'materials', 'material_discounts',
    'rfqs', 'rfq_materials',
    'currency_rates', 'dropdown_options',
];

const HISTORY_RETENTION_MONTHS = 5;
const DEFAULT_OWNER_EMAIL = 'adam@arumi-sn.com';
const DEFAULT_OWNER_PASSWORD = 'qwerty123';
const LEGACY_OWNER_EMAIL = 'owner@arumi.co.id';

function respond(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION
    );
    exit;
}

function fail(int $status, string $message): never
{
    respond($status, ['ok' => false, 'error' => $message]);
}

function cfg(string $key, mixed $default = null): mixed
{
    static $c = null;
    if ($c === null) {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) {
            fail(500, 'File config.php belum dibuat di folder api. Ikuti TUTORIAL_HOSTING.md.');
        }
        $c = require $file;
        if (!is_array($c)) {
            fail(500, 'Isi config.php tidak valid.');
        }
    }
    return $c[$key] ?? $default;
}

function is_debug(): bool
{
    return (bool) cfg('debug', false);
}

function secret(): string
{
    $s = (string) cfg('secret', '');
    if (strlen($s) < 32 || str_starts_with($s, 'GANTI_DENGAN')) {
        fail(500, 'Kunci "secret" di config.php belum diisi (minimal 32 karakter).');
    }
    return $s;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = 'mysql:host=' . cfg('db_host', 'localhost') . ';dbname=' . cfg('db_name', '') . ';charset=utf8mb4';
    $pdo = new PDO($dsn, (string) cfg('db_user', ''), (string) cfg('db_pass', ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
    ]);
    $pdo->exec('SET time_zone = ' . $pdo->quote((string) cfg('timezone', '+07:00')));
    return $pdo;
}

// ───────────────────────── Token ─────────────────────────

function b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64u_decode(string $s): string
{
    $r = base64_decode(strtr($s, '-_', '+/'), true);
    return $r === false ? '' : $r;
}

function make_token(int $uid): string
{
    $days = max(1, (int) cfg('token_days', 7));
    $payload = b64u(json_encode(['uid' => $uid, 'exp' => time() + $days * 86400]));
    return $payload . '.' . b64u(hash_hmac('sha256', $payload, secret(), true));
}

/** Mengembalikan id user dari token yang sah dan belum kedaluwarsa, atau null. */
function read_token(string $token): ?int
{
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }
    $expected = b64u(hash_hmac('sha256', $parts[0], secret(), true));
    if (!hash_equals($expected, $parts[1])) {
        return null;
    }
    $data = json_decode(b64u_decode($parts[0]), true);
    if (!is_array($data) || !isset($data['uid'], $data['exp']) || (int) $data['exp'] < time()) {
        return null;
    }
    return (int) $data['uid'];
}

/**
 * User yang sedang login (dicek ulang ke database tiap permintaan, jadi
 * user yang dihapus / ditolak langsung kehilangan akses).
 */
function require_user(array $in, bool $ownerOnly = false): array
{
    $token = (string) ($in['token'] ?? '');
    if ($token === '' && isset($_SERVER['HTTP_X_AUTH_TOKEN'])) {
        $token = (string) $_SERVER['HTTP_X_AUTH_TOKEN'];
    }
    $uid = $token === '' ? null : read_token($token);
    if ($uid === null) {
        fail(401, 'Sesi login berakhir. Silakan login ulang.');
    }
    $st = db()->prepare("SELECT id, name, position, id_number, email, role, status FROM app_users WHERE id = ? AND status = 'active'");
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        fail(401, 'Akun tidak aktif. Silakan login ulang.');
    }
    if ($ownerOnly && $u['role'] !== 'owner') {
        fail(403, 'Hanya owner yang boleh melakukan ini.');
    }
    return $u;
}

// ───────────────────────── Password ─────────────────────────

function hash_pw(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT);
}

/** Mendukung hash bcrypt baru dan hash lama SHA2(salt + password). */
function verify_pw(string $password, string $salt, string $hash): bool
{
    if (str_starts_with($hash, '$2y$')) {
        return password_verify($password, $hash);
    }
    return hash_equals(strtolower($hash), hash('sha256', $salt . $password));
}

// ───────────────────────── Riwayat & batas percobaan ─────────────────────────

function log_activity(?int $uid, string $uname, string $action, string $module, string $label, ?string $detail = null): void
{
    try {
        $st = db()->prepare('INSERT INTO activity_logs (user_id, user_name, action, module, record_label, detail) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([$uid, $uname, $action, $module, mb_substr($label, 0, 255), $detail]);
    } catch (Throwable $e) {
        // pencatatan gagal tidak boleh menggagalkan aksi utama
    }
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function attempts_count(string $kind, string $col, string $val, int $minutes): int
{
    $st = db()->prepare("SELECT COUNT(*) FROM auth_attempts WHERE kind = ? AND $col = ? AND created_at > DATE_SUB(NOW(), INTERVAL $minutes MINUTE)");
    $st->execute([$kind, $val]);
    return (int) $st->fetchColumn();
}

function note_attempt(string $kind, string $ident): void
{
    $st = db()->prepare('INSERT INTO auth_attempts (kind, ident, ip) VALUES (?, ?, ?)');
    $st->execute([$kind, mb_strtolower(mb_substr($ident, 0, 150)), client_ip()]);
}

function clear_attempts(string $kind, string $ident): void
{
    $st = db()->prepare('DELETE FROM auth_attempts WHERE kind = ? AND ident = ?');
    $st->execute([$kind, mb_strtolower(mb_substr($ident, 0, 150))]);
}

// ───────────────────────── Pemeriksaan SQL (jalur `query`) ─────────────────────────

/**
 * Jalur `query` hanya untuk data bisnis. Pemeriksaan di sini memastikan
 * hanya 1 perintah SELECT / INSERT / UPDATE / DELETE ke tabel yang
 * diizinkan. Nilai selalu lewat parameter (?), tidak pernah disambung ke
 * teks SQL.
 */
function validate_sql(string $sql): void
{
    $s = trim($sql);
    if ($s === '' || strlen($s) > 20000) {
        fail(400, 'Perintah tidak valid.');
    }
    if (str_contains($s, ';') || preg_match('/--|\/\*|\*\/|#|@|`/', $s)) {
        fail(403, 'Perintah ditolak.');
    }
    if (!preg_match('/^(select|insert|update|delete)\b/i', $s)) {
        fail(403, 'Jenis perintah tidak diizinkan.');
    }
    $deny = '/\b(app_users|activity_logs|auth_attempts|information_schema|performance_schema|mysql|sys|'
        . 'outfile|dumpfile|load_file|sleep|benchmark|get_lock|release_lock|master_pos_wait)\b/i';
    if (preg_match($deny, $s)) {
        fail(403, 'Perintah ditolak.');
    }
    if (preg_match_all('/\b(?:from|join|into|update)\s+([a-z_][a-z0-9_]*)/i', $s, $m)) {
        foreach ($m[1] as $table) {
            if (!in_array(strtolower($table), ALLOWED_TABLES, true)) {
                fail(403, 'Tabel tidak diizinkan.');
            }
        }
    }
}
