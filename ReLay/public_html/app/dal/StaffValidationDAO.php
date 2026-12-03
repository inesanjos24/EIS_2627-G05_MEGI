<?php
require_once __DIR__ . '/AdminDAO.php';

/**
 * StaffValidationDAO — staff accounts for the Staff management page
 * (table users of 01_schema.sql, role = 'staff') — DAL, PDO prepared
 * statements only.
 *
 * users.status: pending → active | rejected, active ⇄ inactive
 * ("Deactivated" on the page is 'inactive' in the database).
 */
class StaffValidationDAO extends AdminDAO
{
    private const COLUMNS =
        'id, name, email, phone, status, created_at, validated_at, status_since';

    /** Accounts waiting for the admin, oldest request first. */
    public function findPending(): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . " FROM users
              WHERE role = 'staff' AND status = 'pending'
              ORDER BY created_at, id"
        );
        $stmt->execute();
        return array_map([self::class, 'shape'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Validated staff (active and inactive), alphabetical, one page.
     *
     * @param string[] $statuses e.g. ['active'] or ['active', 'inactive']
     * @return array{items: array, total: int}
     */
    public function findStaff(array $statuses, int $limit, int $offset): array
    {
        $in = implode(', ', array_fill(0, count($statuses), '?'));

        $count = $this->db->prepare("SELECT COUNT(*) FROM users WHERE role = 'staff' AND status IN ($in)");
        $count->execute(array_values($statuses));
        $total = (int) $count->fetchColumn();

        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . " FROM users
              WHERE role = 'staff' AND status IN ($in)
              ORDER BY name, id
              LIMIT ? OFFSET ?"
        );
        $i = 1;
        foreach ($statuses as $status) {
            $stmt->bindValue($i++, $status, PDO::PARAM_STR);
        }
        $stmt->bindValue($i++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items' => array_map([self::class, 'shape'], $stmt->fetchAll(PDO::FETCH_ASSOC)),
            'total' => $total,
        ];
    }

    /** One staff account, or null when the id is not a staff member. */
    public function find(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . " FROM users WHERE id = :id AND role = 'staff'");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? self::shape($row) : null;
    }

    /** KPIs of the page: pending, active, inactive, validations this month. */
    public function counts(): array
    {
        $stmt = $this->db->prepare(
            "SELECT
               SUM(status = 'pending')  AS pending,
               SUM(status = 'active')   AS active,
               SUM(status = 'inactive') AS inactive
               FROM users WHERE role = 'staff'"
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // from the history, so it still counts people deactivated later
        $month = $this->db->prepare(
            "SELECT COUNT(*) FROM admin_activity
              WHERE action = 'staff_validated'
                AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                AND created_at <  DATE_FORMAT(CURDATE(), '%Y-%m-01') + INTERVAL 1 MONTH"
        );
        $month->execute();

        return [
            'pending'                => (int) ($row['pending'] ?? 0),
            'active'                 => (int) ($row['active'] ?? 0),
            'inactive'               => (int) ($row['inactive'] ?? 0),
            'validations_this_month' => (int) $month->fetchColumn(),
        ];
    }

    /**
     * Moves an account from one status to another and logs it, in one
     * transaction. The WHERE on the current status means two admins
     * clicking at the same time can't both change it.
     *
     * @return bool false when the account was not in $from any more
     */
    public function changeStatus(int $id, string $from, string $to, ?int $adminId,
                                 string $action, ?string $details = null): bool
    {
        $this->db->beginTransaction();
        try {
            // validating (or rejecting) a request records who decided and when
            $decision = $from === 'pending' ? ', validated_at = NOW(), validated_by = :admin' : '';
            $stmt = $this->db->prepare(
                "UPDATE users SET status = :to, status_since = NOW() $decision
                  WHERE id = :id AND role = 'staff' AND status = :from"
            );
            $params = [':to' => $to, ':id' => $id, ':from' => $from];
            if ($decision !== '') {
                $params[':admin'] = $adminId;
            }
            $stmt->execute($params);

            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $name = $this->db->prepare('SELECT name FROM users WHERE id = :id');
            $name->execute([':id' => $id]);
            $this->logActivity($adminId, $action, $id, $name->fetchColumn() ?: null, $details);

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Row → the shape sent to the browser. */
    private static function shape(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'name'         => $row['name'],
            'email'        => $row['email'],
            'phone'        => $row['phone'],
            'status'       => $row['status'],
            'requested_at' => self::iso($row['created_at']),
            // "Member since": the day the admin validated the account
            'member_since' => self::iso($row['validated_at'] ?? $row['created_at']),
            'status_since' => self::iso($row['status_since']),
        ];
    }
}
