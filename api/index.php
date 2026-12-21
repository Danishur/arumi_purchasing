<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// ───────────── Pemeriksaan awal ─────────────
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-Auth-Token');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' && ($_GET['action'] ?? '') !== 'ping') {
    fail(405, 'Gunakan metode POST.');
}

if (cfg('require_https', true)) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    if (!$https) {
        fail(403, 'Koneksi harus memakai HTTPS.');
    }
}

$raw = file_get_contents('php://input') ?: '';
if (strlen($raw) > 5_000_000) {
    fail(413, 'Data terlalu besar.');
}
$in = $raw === '' ? [] : json_decode($raw, true);
if (!is_array($in)) {
    $in = [];
}
$action = (string) ($in['action'] ?? ($_GET['action'] ?? ''));

try {
    handle($action, $in);
} catch (PDOException $e) {
    $msg = 'Database error.';
    if (is_debug()) {
        $msg .= ' ' . $e->getMessage();
    } else {
        $code = (string) $e->getCode();
        if ($code === '23000') {
            $msg = 'Data bentrok / sudah ada, atau masih dipakai data lain.';
        } elseif ($code === '42S02' || $code === '42S22') {
            $msg = 'Struktur database belum lengkap (tabel/kolom tidak ada). Import database dulu.';
        } elseif ($code === '1045' || $code === '1044' || $code === '2002') {
            $msg = 'Tidak bisa terhubung ke database. Cek config.php.';
        }
    }
    fail(500, $msg);
} catch (Throwable $e) {
    fail(500, is_debug() ? $e->getMessage() : 'Terjadi kesalahan di server.');
}

// ───────────── Router ─────────────
function handle(string $action, array $in): void
{
    switch ($action) {
        case 'ping':
            db()->query('SELECT 1');
            respond(200, ['ok' => true, 'time' => date('c')]);
        case 'init':
            do_init();
        case 'login':
            do_login($in);
        case 'register':
            do_register($in);
        case 'request_reset':
            do_request_reset($in);
        case 'me':
            respond(200, ['ok' => true, 'user' => require_user($in)]);
        case 'query':
            do_query($in);
        case 'log':
            do_log($in);
        case 'users_active':
        case 'users_pending':
        case 'user_approve':
        case 'user_reject':
        case 'reset_approve':
        case 'reset_reject':
        case 'user_delete':
        case 'user_set_password':
        case 'logs':
            do_owner($action, $in);
        default:
            fail(400, 'Aksi tidak dikenal.');
    }
}

// ───────────── init (aman dijalankan berulang) ─────────────
function do_init(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        position VARCHAR(100) NULL,
        id_number VARCHAR(100) NULL,
        email VARCHAR(150) NOT NULL UNIQUE,
        password_salt VARCHAR(64) NOT NULL,
        password_hash VARCHAR(64) NOT NULL,
        pending_salt VARCHAR(64) NULL,
        pending_hash VARCHAR(64) NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'user',
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        approved_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NULL,
        user_name VARCHAR(150) NULL,
        action VARCHAR(20) NOT NULL,
        module VARCHAR(40) NOT NULL,
        record_label VARCHAR(255) NULL,
        detail TEXT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_activity_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS auth_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(20) NOT NULL,
        ident VARCHAR(150) NOT NULL,
        ip VARCHAR(45) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_kind_ident (kind, ident),
        KEY idx_kind_ip (kind, ip)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Migrasi owner lama
    $taken = $pdo->prepare('SELECT COUNT(*) FROM app_users WHERE LOWER(email) = LOWER(?)');
    $taken->execute([DEFAULT_OWNER_EMAIL]);
    if ((int) $taken->fetchColumn() === 0) {
        $st = $pdo->prepare("UPDATE app_users SET email = ?, password_salt = '', password_hash = ?, pending_salt = NULL, pending_hash = NULL
            WHERE role = 'owner' AND LOWER(email) = LOWER(?)");
        $st->execute([DEFAULT_OWNER_EMAIL, hash_pw(DEFAULT_OWNER_PASSWORD), LEGACY_OWNER_EMAIL]);
    }

    // Seed owner bila belum ada
    $has = (int) $pdo->query("SELECT COUNT(*) FROM app_users WHERE role = 'owner'")->fetchColumn();
    if ($has === 0) {
        $st = $pdo->prepare("INSERT INTO app_users (name, position, id_number, email, password_salt, password_hash, role, status, approved_at)
            VALUES ('Owner', 'Owner', '-', ?, '', ?, 'owner', 'active', NOW())");
        $st->execute([DEFAULT_OWNER_EMAIL, hash_pw(DEFAULT_OWNER_PASSWORD)]);
    }

    $pdo->exec('DELETE FROM activity_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . HISTORY_RETENTION_MONTHS . ' MONTH)');
    $pdo->exec('DELETE FROM auth_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    respond(200, ['ok' => true]);
}

// ───────────── Auth publik ─────────────
function user_json(array $u): array
{
    return [
        'id' => (int) $u['id'], 'name' => $u['name'], 'position' => $u['position'],
        'id_number' => $u['id_number'], 'email' => $u['email'], 'role' => $u['role'], 'status' => $u['status'],
    ];
}

function do_login(array $in): void
{
    $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
    $pw = (string) ($in['password'] ?? '');
    if (attempts_count('login', 'ident', $email, 15) >= 8 || attempts_count('login', 'ip', client_ip(), 15) >= 40) {
        fail(429, 'Terlalu banyak percobaan login. Coba lagi 15 menit lagi.');
    }
    $st = db()->prepare('SELECT * FROM app_users WHERE LOWER(email) = ? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u || !verify_pw($pw, (string) $u['password_salt'], (string) $u['password_hash'])) {
        note_attempt('login', $email);
        fail(401, 'User / email atau password salah.');
    }
    if ($u['status'] === 'pending') {
        fail(403, 'Akun kamu masih menunggu persetujuan owner.');
    }
    if ($u['status'] === 'rejected') {
        fail(403, 'Pendaftaran akun kamu ditolak owner.');
    }
    clear_attempts('login', $email);
    if (!str_starts_with((string) $u['password_hash'], '$2y$')) {
        db()->prepare("UPDATE app_users SET password_hash = ?, password_salt = '' WHERE id = ?")
            ->execute([hash_pw($pw), $u['id']]);
    }
    respond(200, ['ok' => true, 'token' => make_token((int) $u['id']), 'user' => user_json($u)]);
}

function do_register(array $in): void
{
    if (attempts_count('register', 'ip', client_ip(), 60) >= 10) {
        fail(429, 'Terlalu banyak permintaan. Coba lagi nanti.');
    }
    $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 150);
    $position = mb_substr(trim((string) ($in['position'] ?? '')), 0, 100);
    $idNumber = mb_substr(trim((string) ($in['id_number'] ?? '')), 0, 100);
    $email = mb_substr(trim((string) ($in['email'] ?? '')), 0, 150);
    $pw = (string) ($in['password'] ?? '');
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail(400, 'Nama dan email yang valid wajib diisi.');
    }
    if (strlen($pw) < 6) {
        fail(400, 'Password minimal 6 karakter.');
    }
    note_attempt('register', $email);
    $st = db()->prepare('SELECT id, status FROM app_users WHERE LOWER(email) = LOWER(?)');
    $st->execute([$email]);
    $ex = $st->fetch(PDO::FETCH_ASSOC);
    if ($ex) {
        if ($ex['status'] !== 'rejected') {
            fail(409, 'Email ini sudah terdaftar.');
        }
        db()->prepare("UPDATE app_users SET name = ?, position = ?, id_number = ?, password_salt = '', password_hash = ?,
            status = 'pending', created_at = NOW() WHERE id = ?")
            ->execute([$name, $position, $idNumber, hash_pw($pw), $ex['id']]);
        respond(200, ['ok' => true]);
    }
    db()->prepare("INSERT INTO app_users (name, position, id_number, email, password_salt, password_hash, role, status)
        VALUES (?, ?, ?, ?, '', ?, 'user', 'pending')")
        ->execute([$name, $position, $idNumber, $email, hash_pw($pw)]);
    respond(200, ['ok' => true]);
}

function do_request_reset(array $in): void
{
    if (attempts_count('reset', 'ip', client_ip(), 60) >= 10) {
        fail(429, 'Terlalu banyak permintaan. Coba lagi nanti.');
    }
    $email = trim((string) ($in['email'] ?? ''));
    $pw = (string) ($in['new_password'] ?? '');
    if (strlen($pw) < 6) {
        fail(400, 'Password minimal 6 karakter.');
    }
    note_attempt('reset', $email);
    $chk = db()->prepare("SELECT id FROM app_users WHERE LOWER(email) = LOWER(?) AND status = 'active'");
    $chk->execute([$email]);
    $id = $chk->fetchColumn();
    if (!$id) {
        fail(404, 'Email tidak ditemukan atau akun belum aktif.');
    }
    db()->prepare("UPDATE app_users SET pending_salt = '', pending_hash = ? WHERE id = ?")->execute([hash_pw($pw), $id]);
    respond(200, ['ok' => true]);
}

// ───────────── Jalur query data bisnis ─────────────
function bind_value(mixed $v): mixed
{
    if (is_array($v)) {
        fail(400, 'Parameter tidak valid.');
    }
    return is_bool($v) ? ($v ? 1 : 0) : $v;
}

function do_query(array $in): void
{
    require_user($in);
    $sql = (string) ($in['sql'] ?? '');
    validate_sql($sql);
    $params = $in['params'] ?? [];
    if (!is_array($params)) {
        fail(400, 'Parameter tidak valid.');
    }
    $params = array_map('bind_value', array_values($params));

    $pdo = db();
    $st = $pdo->prepare($sql);
    foreach ($params as $i => $p) {
        $type = match (true) {
            is_int($p) => PDO::PARAM_INT,
            $p === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
        $st->bindValue($i + 1, is_float($p) ? json_encode($p) : $p, $type);
    }
    $st->execute();

    $columns = [];
    $rows = [];
    $n = $st->columnCount();
    if ($n > 0) {
        for ($i = 0; $i < $n; $i++) {
            $m = $st->getColumnMeta($i);
            $columns[] = ['name' => $m['name'], 'type' => $m['native_type'] ?? 'VAR_STRING'];
        }
        $rows = $st->fetchAll(PDO::FETCH_NUM);
    }
    respond(200, [
        'ok' => true,
        'columns' => $columns,
        'rows' => $rows,
        'insert_id' => (int) $pdo->lastInsertId(),
        'affected' => $n > 0 ? count($rows) : $st->rowCount(),
    ]);
}

function do_log(array $in): void
{
    $u = require_user($in);
    $action = mb_substr((string) ($in['log_action'] ?? ''), 0, 20);
    $module = mb_substr((string) ($in['module'] ?? ''), 0, 40);
    $label = (string) ($in['label'] ?? '');
    $detail = isset($in['detail']) ? (string) $in['detail'] : null;
    if ($action === '' || $module === '') {
        fail(400, 'Data riwayat tidak lengkap.');
    }
    log_activity((int) $u['id'], $u['name'], $action, $module, $label, $detail);
    respond(200, ['ok' => true]);
}

// ───────────── Khusus owner ─────────────
function do_owner(string $action, array $in): void
{
    $owner = require_user($in, true);
    $pdo = db();
    $oid = (int) $owner['id'];
    $oname = (string) $owner['name'];

    if ($action === 'users_active') {
        $r = $pdo->query("SELECT id, name, position, email, role, status FROM app_users WHERE status = 'active' ORDER BY id ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        respond(200, ['ok' => true, 'rows' => $r]);
    }
    if ($action === 'users_pending') {
        $r = $pdo->query("SELECT id, name, position, email, IF(status = 'pending', 'register', 'reset') AS request_type
            FROM app_users WHERE status = 'pending' OR pending_hash IS NOT NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        respond(200, ['ok' => true, 'rows' => $r]);
    }
    if ($action === 'logs') {
        $limit = max(1, min(1000, (int) ($in['limit'] ?? 500)));
        $where = [];
        $params = [];
        $module = (string) ($in['module'] ?? '');
        if ($module !== '') {
            $where[] = 'module = ?';
            $params[] = $module;
        }
        $search = trim((string) ($in['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(user_name LIKE ? OR record_label LIKE ? OR detail LIKE ?)';
            $like = '%' . $search . '%';
            array_push($params, $like, $like, $like);
        }
        $sql = 'SELECT * FROM activity_logs ' . ($where ? 'WHERE ' . implode(' AND ', $where) . ' ' : '')
            . "ORDER BY id DESC LIMIT $limit";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        respond(200, ['ok' => true, 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($action === 'user_set_password') {
        $email = trim((string) ($in['email'] ?? ''));
        $new = (string) ($in['new_password'] ?? '');
        if (strlen($new) < 6) {
            fail(400, 'Password minimal 6 karakter.');
        }
        $st = $pdo->prepare('SELECT id FROM app_users WHERE LOWER(email) = LOWER(?)');
        $st->execute([$email]);
        $id = $st->fetchColumn();
        if (!$id) {
            fail(404, 'User / email tidak ditemukan.');
        }
        $pdo->prepare("UPDATE app_users SET password_salt = '', password_hash = ?, pending_salt = NULL, pending_hash = NULL WHERE id = ?")
            ->execute([hash_pw($new), $id]);
        log_activity($oid, $oname, 'update', 'User', $email, 'Password diganti owner');
        respond(200, ['ok' => true]);
    }

    $id = (int) ($in['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM app_users WHERE id = ?');
    $st->execute([$id]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) {
        fail(404, 'User tidak ditemukan.');
    }
    $label = (string) $t['email'];

    switch ($action) {
        case 'user_approve':
            $pdo->prepare("UPDATE app_users SET status = 'active', approved_at = NOW() WHERE id = ?")->execute([$id]);
            log_activity($oid, $oname, 'update', 'User', $label, 'Akun disetujui');
            break;
        case 'user_reject':
            if ($t['role'] === 'owner') {
                fail(403, 'Akun owner tidak bisa ditolak.');
            }
            $pdo->prepare("UPDATE app_users SET status = 'rejected' WHERE id = ?")->execute([$id]);
            log_activity($oid, $oname, 'update', 'User', $label, 'Akun ditolak');
            break;
        case 'reset_approve':
            $pdo->prepare("UPDATE app_users SET password_salt = COALESCE(pending_salt, ''), password_hash = pending_hash,
                pending_salt = NULL, pending_hash = NULL WHERE id = ? AND pending_hash IS NOT NULL")->execute([$id]);
            log_activity($oid, $oname, 'update', 'User', $label, 'Reset password disetujui');
            break;
        case 'reset_reject':
            $pdo->prepare('UPDATE app_users SET pending_salt = NULL, pending_hash = NULL WHERE id = ?')->execute([$id]);
            log_activity($oid, $oname, 'update', 'User', $label, 'Reset password ditolak');
            break;
        case 'user_delete':
            if ($t['role'] === 'owner') {
                fail(403, 'Akun owner tidak bisa dihapus.');
            }
            if ($id === $oid) {
                fail(403, 'Kamu tidak bisa menghapus akun sendiri.');
            }
            $pdo->prepare('DELETE FROM app_users WHERE id = ?')->execute([$id]);
            log_activity($oid, $oname, 'delete', 'User', $label, 'User dihapus owner');
            break;
    }
    respond(200, ['ok' => true]);
}
