<?php
require_once __DIR__ . '/AdminDAO.php';

/**
 * AdminActivityDAO — reads the history of admin actions
 * (admin_activity, 04_admin.sql) — DAL, PDO prepared statements only.
 * Lines are written by the other admin DAOs through logActivity().
 */
class AdminActivityDAO extends AdminDAO
{
    /** Newest first; the admin's name comes from users. */
    public function findRecent(int $limit): array
    {
        $stmt = $this->db->prepare(
            'SELECT a.id, a.action, a.admin_id, u.name AS admin_name,
                    a.target_user_id, a.target_name, a.details, a.created_at
               FROM admin_activity a
               LEFT JOIN users u ON u.id = a.admin_id
              ORDER BY a.created_at DESC, a.id DESC
              LIMIT :limit'
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(function (array $row): array {
            return [
                'id'             => (int) $row['id'],
                'action'         => $row['action'],
                'admin_id'       => $row['admin_id'] !== null ? (int) $row['admin_id'] : null,
                'admin_name'     => $row['admin_name'],
                'target_user_id' => $row['target_user_id'] !== null ? (int) $row['target_user_id'] : null,
                'target_name'    => $row['target_name'],
                'details'        => $row['details'],
                'created_at'     => self::iso($row['created_at']),
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
