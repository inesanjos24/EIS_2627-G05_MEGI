<?php
/**
 * AdminDAO — base of the admin DAOs (Settings, StaffValidation, …).
 *
 * Holds the two things they all share:
 *   - how to get the PDO connection of core/Database.php (Inês). This
 *     is the only place that knows it: if the method has another
 *     name, change it here;
 *   - logActivity(): one line in admin_activity (04_admin.sql).
 */
abstract class AdminDAO
{
    protected PDO $db;

    /** @param PDO|null $db the shared connection; null = the one from core/Database.php */
    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? self::connection();
    }

    /**
     * Writes what an admin did. Call it inside the same transaction as
     * the change, so the history never misses one.
     */
    protected function logActivity(?int $adminId, string $action, ?int $targetUserId = null,
                                   ?string $targetName = null, ?string $details = null): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO admin_activity (admin_id, action, target_user_id, target_name, details)
             VALUES (:admin_id, :action, :target_user_id, :target_name, :details)'
        );
        $stmt->execute([
            ':admin_id'       => $adminId,
            ':action'         => $action,
            ':target_user_id' => $targetUserId,
            ':target_name'    => $targetName,
            ':details'        => $details,
        ]);
    }

    /** "2026-11-15 10:24:00" -> "2026-11-15T10:24:00" (ISO 8601 for the browser) */
    protected static function iso(?string $datetime): ?string
    {
        return $datetime === null ? null : str_replace(' ', 'T', $datetime);
    }

    private static function connection(): PDO
    {
        require_once __DIR__ . '/../core/Database.php';
        foreach (['getConnection', 'connect', 'get', 'pdo'] as $method) {
            if (method_exists('Database', $method)) {
                return Database::$method();
            }
        }
        throw new RuntimeException('Database: no method returns the PDO connection.');
    }
}
