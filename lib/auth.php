<?php
// Session-based authentication against the v8 users table.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

// Signed-in users are logged out after this long without activity (OWASP A07).
const SESSION_IDLE_SECONDS = 1800;

if (session_status() === PHP_SESSION_NONE) {
    $forwardedProto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';
    // Reject session ids the server did not issue, and keep session data long
    // enough that SESSION_IDLE_SECONDS, not garbage collection, decides expiry.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string) (SESSION_IDLE_SECONDS + 600));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function attempt_login(string $email, string $password): bool
{
    $stmt = db()->prepare('SELECT * FROM users WHERE email = :email AND is_active = TRUE');
    $stmt->execute(['email' => strtolower(trim($email))]);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true); // prevents session fixation
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['role']    = $user['role'];
        $_SESSION['last_activity'] = time();
        return true;
    }
    return false;
}

function logout(): void
{
    $_SESSION = [];
    session_destroy();
}

// Returns the logged-in user row (fresh from DB) or null for guests.
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            // End the session after too long without activity.
            $last = (int) ($_SESSION['last_activity'] ?? 0);
            if ($last > 0 && time() - $last > SESSION_IDLE_SECONDS) {
                logout();
                session_start(); // fresh, empty session so the notice survives the redirect
                flash_set('ok', 'You were signed out after 30 minutes of inactivity.');
                return null;
            }
            $_SESSION['last_activity'] = time();
            $stmt = db()->prepare(
                'SELECT id, role, first_name, last_name, email, phone
                   FROM users WHERE id = :id AND is_active = TRUE'
            );
            $stmt->execute(['id' => $_SESSION['user_id']]);
            $user = $stmt->fetch() ?: null;
        }
    }
    return $user;
}

function require_login(): array
{
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    $u = current_user();
    if (!$u) {
        redirect('/login.php');
    }
    return $u;
}

function require_role(string ...$roles): array
{
    $u = require_login();
    if (!in_array($u['role'], $roles, true)) {
        stop_page(403, 'No access', 'Your account cannot open this page.');
    }
    return $u;
}

function home_for(string $role): string
{
    return match ($role) {
        'admin'             => '/admin/dashboard.php',
        'inventory_staff'   => '/inventory/dashboard.php',
        'sales_staff'       => '/sales/dashboard.php',
        'delivery_staff'    => '/delivery/dashboard.php',
        'upholstery_worker' => '/worker/dashboard.php',
        default             => '/',
    };
}
