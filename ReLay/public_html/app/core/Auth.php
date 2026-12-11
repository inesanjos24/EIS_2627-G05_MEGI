<?php
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Response.php';
require_once __DIR__ . '/../dal/UserDAO.php';
require_once __DIR__ . '/../models/User.php';

/**
 * Auth — who is signed in (PHP session) and what they may open.
 *
 *   Auth::user()                       the signed-in user, or null
 *   Auth::requireLogin()               401 unless signed in
 *   Auth::requireRole('staff', …)      401 / 403 unless signed in, ACTIVE and with one of the roles
 *   Auth::login($user) / Auth::logout()   used by AuthService (api/auth.php)
 *
 * The session only keeps id, role and name ($_SESSION['user']). On every
 * request user() reads the account again (UserDAO), so an account that
 * staff or the admin deactivates loses access straight away, even with
 * the session still open.
 *
 * Who may sign in is decided in User::canSignIn(): active accounts and
 * couriers still pending (they only see their profile). requireRole()
 * asks for an ACTIVE account, so a pending courier can't use the other
 * courier endpoints until staff validates him.
 */
class Auth
{
    /** @var array|null the user of this request (read once) */
    private static ?array $current = null;
    private static bool $loaded = false;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start([
                'cookie_httponly'  => true,     // JavaScript can't read the session cookie
                'cookie_samesite'  => 'Lax',    // Lax: the session survives the redirect back from MockGateway
                'use_strict_mode'  => true,     // ids the server didn't create are refused
            ]);
        }
    }

    /** @return array|null ['id', 'role', 'name', 'status'] of the signed-in user */
    public static function user(): ?array
    {
        if (self::$loaded) {
            return self::$current;
        }
        self::start();
        self::$loaded = true;

        $id = (int) ($_SESSION['user']['id'] ?? 0);
        if ($id <= 0) {
            return self::$current = null;
        }

        $row = (new UserDAO())->findSessionUser($id);
        if ($row === null || !User::canSignIn($row['role'], $row['status'])) {
            self::logout();   // removed, deactivated or rejected meanwhile
            return null;
        }

        $user = [
            'id'     => (int) $row['id'],
            'role'   => $row['role'],
            'name'   => $row['name'],
            'status' => $row['status'],
        ];
        $_SESSION['user'] = ['id' => $user['id'], 'role' => $user['role'], 'name' => $user['name']];
        return self::$current = $user;
    }

    /** Stops with 401 unless someone is signed in (any status that can sign in). */
    public static function requireLogin(): array
    {
        $user = self::user();
        if ($user === null) {
            Response::error('Not signed in.', 401);
        }
        return $user;
    }

    /** Stops with 401/403 unless the user is active and has one of the roles. */
    public static function requireRole(string ...$roles): array
    {
        $user = self::requireLogin();
        if (!in_array($user['role'], $roles, true)) {
            Response::error('You do not have access to this page.', 403);
        }
        if ($user['status'] !== 'active') {
            Response::error('Your account is still waiting for validation.', 403);
        }
        return $user;
    }

    /**
     * Starts the session of an account whose password was checked.
     * session_regenerate_id(true): the browser gets a new session id, so
     * an id known before the login (session fixation) is worth nothing.
     */
    public static function login(array $user): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'   => (int) $user['id'],
            'role' => $user['role'],
            'name' => $user['name'],
        ];
        self::$loaded = false;
        self::$current = null;
    }

    /** Ends the session: empties it, deletes the cookie and the file on the server. */
    public static function logout(): void
    {
        self::start();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $p['path'],
                'domain'   => $p['domain'],
                'secure'   => $p['secure'],
                'httponly' => $p['httponly'],
                'samesite' => $p['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
        self::$loaded = true;
        self::$current = null;
    }
}
