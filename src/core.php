<?php
declare(strict_types=1);

// الأساس المشترك: قاعدة البيانات، والجلسة، وCSRF، والدخول، والقالب.

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $file = getenv('APP_DB') ?: APP_DATA . '/app.sqlite';
        $new = !is_file($file);
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
        if ($file !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL; PRAGMA synchronous = NORMAL');
        }
        $pdo->exec(SCHEMA);
        if ($new && $file !== ':memory:') {
            @chmod($file, 0600);
        }
    }
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}

function one(string $sql, array $args = []): ?array
{
    $r = q($sql, $args)->fetch();
    return $r === false ? null : $r;
}

function e(string|int|float|null $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name(APP_SESSION);
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function check_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals(csrf_token(), (string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(400);
        exit('انتهت صلاحية النموذج. ارجع وأعد المحاولة.');
    }
}

function flash(?string $msg = null, string $type = 'ok'): ?array
{
    if ($msg !== null) {
        $_SESSION['flash'] = [$msg, $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function url(string $route, array $args = []): string
{
    return '?' . http_build_query(['r' => $route] + $args);
}

function post(string $k, string $default = ''): string
{
    return trim((string) ($_POST[$k] ?? $default));
}

function user(): ?array
{
    return isset($_SESSION['uid']) ? one('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]) : null;
}

function require_login(): array
{
    $u = user();
    if (!$u) {
        redirect(url('login'));
    }
    return $u;
}

/**
 * تحديد محاولات الدخول في قاعدة البيانات: 5 محاولات خاطئة لكل IP خلال 15 دقيقة.
 * يعيد عدد الثواني المتبقية للحظر أو 0.
 */
function login_blocked(string $ip): int
{
    q('DELETE FROM login_attempts WHERE at < ?', [time() - 900]);
    $r = one('SELECT COUNT(*) n, MIN(at) first FROM login_attempts WHERE ip = ?', [$ip]);
    return (int) $r['n'] >= 5 ? max(1, (int) $r['first'] + 900 - time()) : 0;
}

function login_failed(string $ip): void
{
    q('INSERT INTO login_attempts (ip, at) VALUES (?, ?)', [$ip, time()]);
}

function attempt_login(string $email, string $password): ?array
{
    $u = one('SELECT * FROM users WHERE email = ? COLLATE NOCASE', [$email]);
    // نتحقق من تجزئة حتى لو لم يوجد البريد، كي لا يكشف زمن الرد وجود الحساب
    $hash = $u['password'] ?? '$2y$10$WIG2IFfNU6yX4iXiyBjvkumngiI3p8xoX8hiakvFPzJv17zPX03hy';
    $ok = password_verify($password, $hash);
    if (!$u || !$ok) {
        return null;
    }
    if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = $u['id'];
    return $u;
}

function send_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; frame-ancestors 'none'");
}
