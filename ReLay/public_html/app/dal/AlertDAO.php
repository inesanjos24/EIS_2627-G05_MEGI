<?php
require_once __DIR__ . '/../core/Database.php';

/**
 * AlertDAO — alerts and who read them — DAL, PDO prepared statements only.
 *
 * Tables of 01_schema.sql:
 *   alerts            one alert, about a vehicle OR an order (ck_alerts_source)
 *   alert_recipients  who gets it and when they read it (is_read, read_at)
 *
 * Vehicle alerts are "live": an alert is only listed while what it
 * says is still true (the document is still expired / expiring with the
 * same date, the new certificate is still waiting). So renewing a
 * document makes its alert go away without deleting the history.
 */
class AlertDAO
{
    /**
     * WHERE part that keeps only the alerts that still apply (needs the
     * aliases a = alerts, v = vehicles). %1$d = days of the "expiring" window.
     */
    private const LIVE = "(
           (a.order_id IS NOT NULL AND a.created_at >= NOW() - INTERVAL 30 DAY)
        OR (a.alert_type = 'insurance_expired' AND v.status IN ('approved', 'blocked')
            AND v.insurance_expiry_date < CURDATE() AND a.created_at >= v.insurance_expiry_date)
        OR (a.alert_type = 'inspection_expired' AND v.status IN ('approved', 'blocked')
            AND v.inspection_expiry_date < CURDATE() AND a.created_at >= v.inspection_expiry_date)
        OR (a.alert_type = 'insurance_expiring' AND v.status = 'approved'
            AND v.insurance_expiry_date >= CURDATE() AND v.insurance_expiry_date <= CURDATE() + INTERVAL %1\$d DAY
            AND a.created_at >= v.insurance_expiry_date - INTERVAL %1\$d DAY)
        OR (a.alert_type = 'inspection_expiring' AND v.status = 'approved'
            AND v.inspection_expiry_date >= CURDATE() AND v.inspection_expiry_date <= CURDATE() + INTERVAL %1\$d DAY
            AND a.created_at >= v.inspection_expiry_date - INTERVAL %1\$d DAY)
        OR (a.alert_type = 'certificate_submitted' AND EXISTS (
              SELECT 1 FROM vehicle_documents d
               WHERE d.vehicle_id = a.vehicle_id AND d.status = 'pending' AND d.submitted_at <= a.created_at)
            -- only the newest alert of the vehicle: it already covers the older uploads
            AND NOT EXISTS (SELECT 1 FROM alerts a2
                             WHERE a2.vehicle_id = a.vehicle_id AND a2.alert_type = 'certificate_submitted' AND a2.id > a.id))
    )";

    /** WHERE part for one kind of alert: documents (vehicles) or orders. */
    private const KINDS = [
        'documents' => 'a.vehicle_id IS NOT NULL',
        'orders'    => 'a.order_id IS NOT NULL',
    ];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /* =================== keeping the alerts up to date =================== */

    /**
     * Named lock of MySQL: two requests refreshing at the same moment
     * would both see "no alert yet" and create it twice.
     */
    public function lock(): bool
    {
        $stmt = $this->db->prepare("SELECT GET_LOCK('relay_alert_refresh', 3)");
        $stmt->execute();
        return (int) $stmt->fetchColumn() === 1;
    }

    public function unlock(): void
    {
        $this->db->prepare("SELECT RELEASE_LOCK('relay_alert_refresh')")->execute();
    }

    /**
     * Expired insurance or inspection → the approved vehicle is blocked
     * (decision of the group, 'blocked' in vehicle_statuses). Staff
     * approving a new certificate puts it back to approved.
     * @return int vehicles blocked now
     */
    public function blockExpiredVehicles(): int
    {
        $stmt = $this->db->prepare(
            "UPDATE vehicles SET status = 'blocked'
              WHERE status = 'approved'
                AND (insurance_expiry_date < CURDATE() OR inspection_expiry_date < CURDATE())"
        );
        $stmt->execute();
        return $stmt->rowCount();
    }

    /**
     * Documents of approved / blocked vehicles that are expired, or that
     * expire within $days days (today included), and still have no alert for that date.
     *
     * @param string $kind 'expired' | 'expiring'
     * @return array rows: vehicle_id, doc ('insurance' | 'inspection'), expiry_date, plate, type, courier_id, courier_name
     */
    public function documentsWithoutAlert(string $kind, int $days): array
    {
        if (!in_array($kind, ['expired', 'expiring'], true)) {
            throw new InvalidArgumentException('kind must be expired or expiring.');
        }
        $parts = [];
        foreach (['insurance', 'inspection'] as $doc) {
            $col = "v.{$doc}_expiry_date";
            if ($kind === 'expired') {
                $when = "v.status IN ('approved', 'blocked') AND $col < CURDATE()";
                $since = $col;
            } else {
                $when = "v.status = 'approved' AND $col >= CURDATE() AND $col <= CURDATE() + INTERVAL $days DAY";
                $since = "$col - INTERVAL $days DAY";
            }
            $parts[] = "SELECT v.id AS vehicle_id, '$doc' AS doc, $col AS expiry_date, v.license_plate AS plate,
                               t.name AS type, c.id AS courier_id, c.name AS courier_name
                          FROM vehicles v
                          JOIN vehicle_types t ON t.id = v.vehicle_type_id
                          JOIN users c ON c.id = v.courier_id
                         WHERE $when
                           AND NOT EXISTS (SELECT 1 FROM alerts a
                                            WHERE a.vehicle_id = v.id AND a.alert_type = '{$doc}_{$kind}'
                                              AND a.created_at >= $since)";
        }
        $stmt = $this->db->prepare(implode(' UNION ALL ', $parts) . ' ORDER BY expiry_date, plate');
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Vehicles already in use (approved or blocked) with new insurance /
     * inspection certificates that staff has not been told about yet:
     * one row per vehicle (docs = "inspection" or "inspection,insurance").
     */
    public function newCertificatesWithoutAlert(): array
    {
        $stmt = $this->db->prepare(
            "SELECT d.vehicle_id, GROUP_CONCAT(DISTINCT d.doc_type ORDER BY d.doc_type SEPARATOR ',') AS docs,
                    MAX(d.submitted_at) AS submitted_at,
                    v.license_plate AS plate, t.name AS type, c.name AS courier_name
               FROM vehicle_documents d
               JOIN vehicles v ON v.id = d.vehicle_id
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
               JOIN users c ON c.id = v.courier_id
              WHERE d.status = 'pending' AND v.status IN ('approved', 'blocked')
                AND NOT EXISTS (SELECT 1 FROM alerts a
                                 WHERE a.vehicle_id = d.vehicle_id AND a.alert_type = 'certificate_submitted'
                                   AND a.created_at >= d.submitted_at)
              GROUP BY d.vehicle_id, v.license_plate, t.name, c.name
              ORDER BY submitted_at"
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * One alert and its recipients (in the caller's transaction, if any).
     * @param int[] $userIds
     * @return int id of the alert
     */
    public function create(string $type, ?int $vehicleId, ?int $orderId, string $message, array $userIds): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO alerts (alert_type, vehicle_id, order_id, message)
             VALUES (:type, :vehicle, :order_id, :message)'
        );
        $stmt->execute([
            ':type'     => $type,
            ':vehicle'  => $vehicleId,
            ':order_id' => $orderId,
            ':message'  => mb_substr($message, 0, 255),
        ]);
        $alertId = (int) $this->db->lastInsertId();
        $this->addRecipients($alertId, $userIds);
        return $alertId;
    }

    /** Adds users to an alert (again unread if they had read it). */
    public function addRecipients(int $alertId, array $userIds): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO alert_recipients (alert_id, user_id, is_read, read_at)
             VALUES (:alert, :user, 0, NULL)
             ON DUPLICATE KEY UPDATE is_read = 0, read_at = NULL'
        );
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $stmt->execute([':alert' => $alertId, ':user' => $userId]);
        }
    }

    /**
     * Every active staff member gets the vehicle alerts that still apply
     * (also someone validated after the alert was created).
     * @return int recipients added
     */
    public function addStaffToVehicleAlerts(int $days): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO alert_recipients (alert_id, user_id)
             SELECT a.id, s.id
               FROM alerts a
               JOIN vehicles v ON v.id = a.vehicle_id
               JOIN users s ON s.role = 'staff' AND s.status = 'active'
              WHERE " . sprintf(self::LIVE, $days) . "
                AND NOT EXISTS (SELECT 1 FROM alert_recipients r WHERE r.alert_id = a.id AND r.user_id = s.id)"
        );
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Ids of the expiring-document alerts of a vehicle that still apply. */
    public function liveExpiringOf(int $vehicleId, int $days): array
    {
        $stmt = $this->db->prepare(
            "SELECT a.id, a.alert_type
               FROM alerts a
               JOIN vehicles v ON v.id = a.vehicle_id
              WHERE a.vehicle_id = :vehicle
                AND a.alert_type IN ('insurance_expiring', 'inspection_expiring')
                AND " . sprintf(self::LIVE, $days)
        );
        $stmt->execute([':vehicle' => $vehicleId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* =================== reading =================== */

    /**
     * The alerts of one user that still apply: most urgent first
     * (expired, expiring, new certificates, orders), newest first inside.
     *
     * @param string|null $kind       'documents' | 'orders' | null (all)
     * @param bool        $onlyUnread only the ones the user hasn't read
     */
    public function forUser(int $userId, int $days, int $limit, ?string $kind = null, bool $onlyUnread = false): array
    {
        $stmt = $this->db->prepare(
            "SELECT a.id, a.alert_type, t.label AS type_label, a.vehicle_id, a.order_id, a.message, a.created_at,
                    r.is_read, r.read_at,
                    v.license_plate AS plate, vt.name AS vehicle_type, v.status AS vehicle_status,
                    v.insurance_expiry_date, v.inspection_expiry_date,
                    c.id AS courier_id, c.name AS courier_name,
                    -- new certificates the alert is about (certificate_submitted)
                    (SELECT GROUP_CONCAT(DISTINCT d.doc_type ORDER BY d.doc_type SEPARATOR ',')
                       FROM vehicle_documents d
                      WHERE a.alert_type = 'certificate_submitted' AND d.vehicle_id = a.vehicle_id
                        AND d.status = 'pending' AND d.submitted_at <= a.created_at) AS new_docs,
                    (SELECT MAX(d.submitted_at)
                       FROM vehicle_documents d
                      WHERE a.alert_type = 'certificate_submitted' AND d.vehicle_id = a.vehicle_id
                        AND d.status = 'pending' AND d.submitted_at <= a.created_at) AS new_docs_at
               FROM alert_recipients r
               JOIN alerts a ON a.id = r.alert_id
               JOIN alert_types t ON t.code = a.alert_type
               LEFT JOIN vehicles v ON v.id = a.vehicle_id
               LEFT JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
               LEFT JOIN users c ON c.id = v.courier_id
              WHERE r.user_id = :user AND " . sprintf(self::LIVE, $days) . self::kindFilter($kind)
                . ($onlyUnread ? ' AND r.is_read = 0' : '') . "
              ORDER BY CASE
                         WHEN a.alert_type LIKE '%\\_expired' THEN 0
                         WHEN a.alert_type LIKE '%\\_expiring' THEN 1
                         WHEN a.alert_type = 'certificate_submitted' THEN 2
                         ELSE 3
                       END,
                       -- inside a group: the document that ends (or ended) first
                       CASE WHEN a.alert_type LIKE 'insurance%' THEN v.insurance_expiry_date
                            WHEN a.alert_type LIKE 'inspection%' THEN v.inspection_expiry_date
                       END,
                       a.created_at DESC, a.id DESC
              LIMIT :limit"
        );
        $stmt->bindValue(':user', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Alerts of the user that still apply (all of them, or only the unread ones). */
    public function countFor(int $userId, int $days, ?string $kind = null, bool $onlyUnread = true): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*)
               FROM alert_recipients r
               JOIN alerts a ON a.id = r.alert_id
               LEFT JOIN vehicles v ON v.id = a.vehicle_id
              WHERE r.user_id = :user AND ' . sprintf(self::LIVE, $days) . self::kindFilter($kind)
                . ($onlyUnread ? ' AND r.is_read = 0' : '')
        );
        $stmt->execute([':user' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function unreadCount(int $userId, int $days, ?string $kind = null): int
    {
        return $this->countFor($userId, $days, $kind, true);
    }

    /**
     * Marks the user's alerts of one vehicle as read (staff handled them,
     * e.g. "Notify courier"). @param string[] $types alert types
     */
    public function markVehicleRead(int $userId, int $vehicleId, array $types): int
    {
        if (!$types) {
            return 0;
        }
        $in = implode(', ', array_fill(0, count($types), '?'));
        $stmt = $this->db->prepare(
            "UPDATE alert_recipients r
               JOIN alerts a ON a.id = r.alert_id
                SET r.is_read = 1, r.read_at = NOW()
              WHERE r.user_id = ? AND r.is_read = 0 AND a.vehicle_id = ? AND a.alert_type IN ($in)"
        );
        $stmt->execute(array_merge([$userId, $vehicleId], array_values($types)));
        return $stmt->rowCount();
    }

    /**
     * Marks one alert (or all, with $alertId null) as read for the user.
     * @return int rows changed
     */
    public function markRead(int $userId, ?int $alertId): int
    {
        $sql = 'UPDATE alert_recipients SET is_read = 1, read_at = NOW()
                 WHERE user_id = :user AND is_read = 0';
        $params = [':user' => $userId];
        if ($alertId !== null) {
            $sql .= ' AND alert_id = :alert';
            $params[':alert'] = $alertId;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /** ' AND …' for one kind of alert ('' for all). Only fixed SQL, never the request. */
    private static function kindFilter(?string $kind): string
    {
        if ($kind === null) {
            return '';
        }
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('kind must be documents or orders.');
        }
        return ' AND ' . self::KINDS[$kind];
    }

    /** Ids of the active staff members. */
    public function activeStaffIds(): array
    {
        $stmt = $this->db->prepare("SELECT id FROM users WHERE role = 'staff' AND status = 'active'");
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
