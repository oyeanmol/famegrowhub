<?php
/**
 * Shared helper functions for session, CSRF protection, SQLite auth, and rendering.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/db.php';

@ini_set('display_errors', '0');
@ini_set('log_errors', '1');

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(trim(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0])) === 'https');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', '7200');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!session_start()) {
        error_log('FGH session_start failed');
    }
}

/**
 * Return or generate a per-session CSRF token.
 */
function get_csrf_token(): string
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = base64_encode(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

/**
 * Verify a submitted CSRF token against the session token.
 */
function verify_csrf_token(?string $token): bool
{
    if (empty($token) || empty($_SESSION['_csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['_csrf_token'], $token);
}

/**
 * Escape HTML special characters safely.
 */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Return active navbar CSS class when route matches.
 */
function nav_active_class(string $activeNav, string $item): string
{
    return $activeNav === $item ? 'component-navbar-nav-link-active__navbar-public' : '';
}

/**
 * Verify Google reCAPTCHA token server-side when configured via env vars.
 */
function verify_recaptcha_if_configured(?string $responseToken): bool
{
    if (RECAPTCHA_SECRET_KEY === '' || RECAPTCHA_SITE_KEY === '') {
        return true;
    }
    if (empty($responseToken)) {
        return false;
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query([
                'secret' => RECAPTCHA_SECRET_KEY,
                'response' => $responseToken,
                'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '',
            ]),
            'timeout' => 5,
        ],
    ]);
    $raw = @file_get_contents('https://www.google.com/recaptcha/api/siteverify', false, $ctx);
    if ($raw === false) {
        return false;
    }
    $decoded = json_decode($raw, true);
    return !empty($decoded['success']);
}

/**
 * Register a new local user in SQLite with password_hash().
 */
function register_local_user(string $username, string $email, string $whatsapp, string $password): array
{
    $username = trim($username);
    $email = strtolower(trim($email));
    $dbEmail = $email !== '' ? $email : null;
    $mobileRaw = trim($whatsapp);
    $mobileNorm = preg_replace('/\D+/', '', $mobileRaw);
    $storeMobile = $mobileNorm !== '' ? $mobileNorm : $mobileRaw;

    if ($username === '' && $storeMobile !== '') {
        $username = 'u' . $storeMobile;
    }

    try {
        $pdo = get_db();
        $pdo->exec('BEGIN IMMEDIATE');
        if ($dbEmail !== null) {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE username = :u OR email = :e OR (whatsapp != \'\' AND whatsapp = :w) LIMIT 1');
            $stmt->execute([':u' => $username, ':e' => $dbEmail, ':w' => $storeMobile]);
        } else {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE username = :u OR (whatsapp != \'\' AND whatsapp = :w) LIMIT 1');
            $stmt->execute([':u' => $username, ':w' => $storeMobile]);
        }
        if ($stmt->fetch()) {
            $pdo->exec('ROLLBACK');
            return [false, 'An account with this mobile number or username already exists.'];
        }

        $apiKey = bin2hex(random_bytes(32));
        $ins = $pdo->prepare(
            'INSERT INTO users (username, email, whatsapp, password_hash, balance, api_key)
             VALUES (:u, :e, :w, :p, 0.00, :k)'
        );
        $ins->execute([
            ':u' => $username,
            ':e' => $dbEmail,
            ':w' => $storeMobile,
            ':p' => password_hash($password, PASSWORD_DEFAULT),
            ':k' => $apiKey,
        ]);
        $pdo->exec('COMMIT');
        return [true, 'Account created successfully.'];
    } catch (Throwable $e) {
        try {
            if (isset($pdo)) {
                $pdo->exec('ROLLBACK');
            }
        } catch (Throwable $_) {
        }
        error_log('FGH signup error: ' . $e->getMessage());
        if (str_contains($e->getMessage(), 'UNIQUE')) {
            return [false, 'An account with this username, mobile number, or email already exists.'];
        }
        return [false, 'Unable to create account right now. Please try again.'];
    }
}

/**
 * Return best-effort client IP address for rate limiting.
 */
function fgh_client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/**
 * Ensure the lightweight SQLite rate_limits table exists.
 */
function fgh_ensure_rate_limit_table(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS rate_limits (bucket TEXT PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 0, reset_at INTEGER NOT NULL)');
}

/**
 * Return true if the bucket is currently within allowed attempts.
 */
function fgh_rate_limit_check(string $bucket, int $maxAttempts): bool
{
    $pdo = get_db();
    fgh_ensure_rate_limit_table($pdo);
    $stmt = $pdo->prepare('SELECT attempts, reset_at FROM rate_limits WHERE bucket = :b LIMIT 1');
    $stmt->execute([':b' => $bucket]);
    $row = $stmt->fetch();
    if (!$row) {
        return true;
    }
    if ((int) $row['reset_at'] < time()) {
        $pdo->prepare('DELETE FROM rate_limits WHERE bucket = :b')->execute([':b' => $bucket]);
        return true;
    }
    return (int) $row['attempts'] < $maxAttempts;
}

/**
 * Record a rate-limited event in SQLite.
 */
function fgh_rate_limit_hit(string $bucket, int $windowSeconds): void
{
    $pdo = get_db();
    fgh_ensure_rate_limit_table($pdo);
    $now = time();
    $stmt = $pdo->prepare('SELECT attempts, reset_at FROM rate_limits WHERE bucket = :b LIMIT 1');
    $stmt->execute([':b' => $bucket]);
    $row = $stmt->fetch();
    if (!$row || (int) $row['reset_at'] < $now) {
        $pdo->prepare('INSERT OR REPLACE INTO rate_limits (bucket, attempts, reset_at) VALUES (:b, 1, :r)')
            ->execute([':b' => $bucket, ':r' => $now + $windowSeconds]);
    } else {
        $pdo->prepare('UPDATE rate_limits SET attempts = attempts + 1 WHERE bucket = :b')
            ->execute([':b' => $bucket]);
    }
}

/**
 * Clear a rate-limit bucket on successful authentication.
 */
function fgh_rate_limit_clear(string $bucket): void
{
    $pdo = get_db();
    fgh_ensure_rate_limit_table($pdo);
    $pdo->prepare('DELETE FROM rate_limits WHERE bucket = :b')->execute([':b' => $bucket]);
}

/**
 * Authenticate a local user against SQLite with password_verify().
 */
function authenticate_local_user(string $username, string $password): array
{
    $username = trim($username);
    $mobileDigits = preg_replace('/\D+/', '', $username);
    $bucket = 'login:' . fgh_client_ip() . ':' . strtolower($username);
    if (!fgh_rate_limit_check($bucket, 10)) {
        return [false, 'Too many failed login attempts. Please wait 15 minutes and try again.'];
    }

    try {
        $pdo = get_db();
        $stmt = $pdo->prepare(
            'SELECT * FROM users
             WHERE username = :u
                OR (email IS NOT NULL AND email = :u)
                OR (whatsapp != \'\' AND (whatsapp = :u OR (:md != \'\' AND whatsapp = :md)))
             LIMIT 1'
        );
        $stmt->execute([':u' => $username, ':md' => $mobileDigits]);
        $user = $stmt->fetch();
    } catch (Throwable $e) {
        error_log('FGH login query error: ' . $e->getMessage());
        return [false, 'Unable to sign in right now. Please try again.'];
    }

    if (!$user || !password_verify($password, $user['password_hash'])) {
        fgh_rate_limit_hit($bucket, 900);
        return [false, 'Invalid username or password.'];
    }
    if (($user['status'] ?? 'active') === 'suspended') {
        return [false, 'Your account has been suspended. Please contact support.'];
    }

    fgh_rate_limit_clear($bucket);
    session_regenerate_id(true);
    $_SESSION['last_activity'] = time();
    $_SESSION['user'] = [
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'email' => $user['email'],
        'api_key' => $user['api_key'],
    ];

    return [true, 'Signed in successfully.'];
}

/**
 * Create a 1-hour password reset token in SQLite.
 */
function create_password_reset_token(string $email): ?string
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
    $stmt->execute([':e' => $email]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }

    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expiresAt = gmdate('Y-m-d H:i:s', time() + 3600);

    $ins = $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (:uid, :th, :exp)');
    $ins->execute([
        ':uid' => (int) $user['id'],
        ':th' => $tokenHash,
        ':exp' => $expiresAt,
    ]);

    return $rawToken;
}

/**
 * Verify and consume a password reset token, updating the user password.
 */
function complete_password_reset(string $rawToken, string $newPassword): array
{
    $pdo = get_db();
    $tokenHash = hash('sha256', $rawToken);
    $stmt = $pdo->prepare(
        'SELECT id, user_id, expires_at, used_at FROM password_resets WHERE token_hash = :th LIMIT 1'
    );
    $stmt->execute([':th' => $tokenHash]);
    $row = $stmt->fetch();

    if (!$row || $row['used_at'] !== null || strtotime($row['expires_at'] . ' UTC') < time()) {
        return [false, 'This password reset link is invalid or has expired.'];
    }

    $pdo->beginTransaction();
    try {
        $updUser = $pdo->prepare('UPDATE users SET password_hash = :ph WHERE id = :uid');
        $updUser->execute([
            ':ph' => password_hash($newPassword, PASSWORD_DEFAULT),
            ':uid' => (int) $row['user_id'],
        ]);

        $updToken = $pdo->prepare("UPDATE password_resets SET used_at = datetime('now') WHERE id = :id");
        $updToken->execute([':id' => (int) $row['id']]);
        $pdo->commit();
        return [true, 'Password updated successfully. You can now sign in.'];
    } catch (Throwable $e) {
        $pdo->rollBack();
        return [false, 'Unable to update password. Please try again.'];
    }
}

/**
 * Return currently signed-in local user, or null.
 */
function current_local_user(): ?array
{
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return null;
    }
    $maxIdle = 7200; // 2 hours
    if (isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > $maxIdle) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['last_activity'] = time();
    return $_SESSION['user'];
}

/**
 * Redirect unauthenticated visitors to the local login page.
 */
function require_local_auth(): array
{
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
    $sessionUser = current_local_user();
    if ($sessionUser === null || empty($sessionUser['id'])) {
        header('Location: /');
        exit;
    }
    $record = get_user_record((int) $sessionUser['id']);
    if ($record === null || ($record['status'] ?? 'active') === 'suspended') {
        $_SESSION = [];
        header('Location: /');
        exit;
    }
    return $record;
}

/**
 * Fetch fresh user row from SQLite.
 */
function get_user_record(int $userId): ?array
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $userId]);
    $row = $stmt->fetch();
    if ($row) {
        unset($row['password_hash'], $row['twofa_secret']);
    }
    return $row ?: null;
}

/**
 * Currency definitions for the authenticated header switcher.
 */
function get_supported_currencies(): array
{
    return [
        'USD' => ['symbol' => '$', 'rate' => 1.0],
        'BDT' => ['symbol' => '৳', 'rate' => 120.0],
        'EUR' => ['symbol' => '€', 'rate' => 0.92],
        'GBP' => ['symbol' => '£', 'rate' => 0.79],
        'INR' => ['symbol' => '₹', 'rate' => 84.0],
        'PKR' => ['symbol' => 'Rs', 'rate' => 278.0],
    ];
}

/**
 * Handle currency selection via ?currency= and return active currency code.
 */
function get_selected_currency(): string
{
    $currencies = get_supported_currencies();
    if (isset($_GET['currency'])) {
        $req = strtoupper(trim((string) $_GET['currency']));
        if (isset($currencies[$req])) {
            $_SESSION['currency'] = $req;
        }
    }
    $cur = $_SESSION['currency'] ?? 'USD';
    return isset($currencies[$cur]) ? $cur : 'USD';
}

/**
 * Format a USD amount in the active currency.
 */
function format_currency_amount(float $usdAmount, ?string $currency = null): string
{
    $currencies = get_supported_currencies();
    $cur = $currency ?? get_selected_currency();
    $cfg = $currencies[$cur] ?? $currencies['USD'];
    $val = $usdAmount * $cfg['rate'];
    $formatted = ($val == floor($val)) ? number_format($val, 0) : number_format($val, 2);
    return $cfg['symbol'] . $formatted;
}

/**
 * Return active class for authenticated sidebar navigation links.
 */
function auth_nav_active(string $activeNav, string $item): string
{
    return $activeNav === $item ? 'component-navbar-nav-link-active__navbar-private' : '';
}
