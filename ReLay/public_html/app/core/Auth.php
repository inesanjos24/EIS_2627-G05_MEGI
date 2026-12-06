<?php
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Response.php';

/**
 * Auth — who is signed in (PHP session).
 *
 * MINIMAL VERSION made for WP1 while the shared core is not in the
 * repository. The login (not done here) only has to put the user in
 * the session:
 *     $_SESSION['user'] = ['id' => 7, 'role' => 'client', 'name' => 'Ana Ferreira'];
 *
 * While there is no login with PHP, 'dev_user_id' in config.php makes
 * Auth::user() load that user from the database (tests only).
 */
class Auth
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start([
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',   // Lax: the session survives the redirect back from MockGateway
            ]);
        }
    }

    /** @return array|null ['id', 'role', 'name'] of the signed-in user */
    public static function user(): ?array
    {
        self::start();
        if (!empty($_SESSION['user']['id'])) {
            return $_SESSION['user'];
        }
        $devId = (int) Config::get('dev_user_id', 0);
        if ($devId > 0) {
            $stmt = Database::getConnection()->prepare(
                "SELECT id, role, name FROM users WHERE id = :id AND status = 'active'"
            );
            $stmt->execute([':id' => $devId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['id'] = (int) $row['id'];
                return $_SESSION['user'] = $row;
            }
        }
        return null;
    }

    /** Stops with 401/403 unless the user has one of the roles. */
    public static function requireRole(string ...$roles): array
    {
        $user = self::user();
        if ($user === null) {
            Response::error('Not signed in.', 401);
        }
        if (!in_array($user['role'] ?? '', $roles, true)) {
            Response::error('You do not have access to this page.', 403);
        }
        return $user;
    }
}
