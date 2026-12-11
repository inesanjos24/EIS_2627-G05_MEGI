<?php
require_once __DIR__ . '/../core/Database.php';

/**
 * PublicStatsDAO — aggregated numbers anyone can see on the home page
 * (statement, section 3) — DAL, PDO prepared statements only.
 * Only counts: no name, email or address leaves these queries.
 */
class PublicStatsDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** Routes made today: created, started or completed today. */
    public function routesToday(): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM routes
              WHERE status <> 'cancelled'
                AND (created_at >= CURDATE() OR started_at >= CURDATE() OR completed_at >= CURDATE())"
        );
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * Completed deliveries: in total, this week (since Monday), today, and
     * how many were on time (closed by the estimated delivery time, or
     * without one — same rule as the admin dashboard).
     */
    public function deliveries(): array
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(closed_at >= CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY), 0) AS week,
                    COALESCE(SUM(closed_at >= CURDATE()), 0) AS today,
                    COALESCE(SUM(estimated_delivery_at IS NULL OR closed_at <= estimated_delivery_at), 0) AS on_time
               FROM orders
              WHERE status = 'completed'"
        );
        $stmt->execute();
        return array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** Couriers validated by staff and active now. */
    public function activeCouriers(): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM users WHERE role = 'courier' AND status = 'active'");
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /**
     * Vehicles in service by type (approved, insurance and inspection
     * valid today) and how many couriers have one of that type. Every
     * type appears, also with 0 (LEFT JOIN + GROUP BY).
     */
    public function vehiclesByType(): array
    {
        $stmt = $this->db->prepare(
            "SELECT t.name AS type, COUNT(v.id) AS vehicles, COUNT(DISTINCT v.courier_id) AS couriers
               FROM vehicle_types t
               LEFT JOIN vehicles v ON v.vehicle_type_id = t.id AND v.status = 'approved'
                     AND v.insurance_expiry_date >= CURDATE() AND v.inspection_expiry_date >= CURDATE()
              GROUP BY t.id, t.name
              ORDER BY t.id"
        );
        $stmt->execute();
        return array_map(function (array $row): array {
            return ['type' => $row['type'], 'vehicles' => (int) $row['vehicles'], 'couriers' => (int) $row['couriers']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
