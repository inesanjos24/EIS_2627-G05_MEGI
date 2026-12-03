<?php
require_once __DIR__ . '/AdminDAO.php';

/**
 * StatsDAO — the numbers of the Operational dashboard and of the
 * Finance page (tables of 01_schema.sql) — DAL, PDO prepared statements
 * only. Every method takes the period as 'Y-m-d H:i:s' strings:
 * $from included, $to excluded.
 */
class StatsDAO extends AdminDAO
{
    /* ---------------- users and vehicles ---------------- */

    /**
     * Accounts per role and status, and how many were created since $since.
     * @return array role => status => ['total' => int, 'new' => int]
     */
    public function userCounts(string $since): array
    {
        $stmt = $this->db->prepare(
            'SELECT role, status, COUNT(*) AS total, SUM(created_at >= :since) AS new_ones
               FROM users GROUP BY role, status'
        );
        $stmt->execute([':since' => $since]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['role']][$row['status']] = ['total' => (int) $row['total'], 'new' => (int) $row['new_ones']];
        }
        return $out;
    }

    /**
     * Approved vehicles, how many have a document that expires by
     * $expiryLimit, and approved vehicles per type (every type, even 0).
     */
    public function vehicleCounts(string $expiryLimit): array
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS approved,
                    COALESCE(SUM(LEAST(insurance_expiry_date, inspection_expiry_date) <= :lim), 0) AS expiring
               FROM vehicles WHERE status = 'approved'"
        );
        $stmt->execute([':lim' => $expiryLimit]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $types = $this->db->prepare(
            "SELECT t.name, COUNT(v.id) AS total
               FROM vehicle_types t
               LEFT JOIN vehicles v ON v.vehicle_type_id = t.id AND v.status = 'approved'
              GROUP BY t.id, t.name ORDER BY t.id"
        );
        $types->execute();

        return [
            'approved' => (int) $row['approved'],
            'expiring' => (int) $row['expiring'],
            'by_type'  => array_map(function ($t) {
                return ['type' => $t['name'], 'total' => (int) $t['total']];
            }, $types->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    /* ---------------- orders and routes ---------------- */

    /** Orders created in the period, per status. @return array status => count */
    public function ordersByStatus(string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            'SELECT status, COUNT(*) AS total FROM orders
              WHERE created_at >= :from AND created_at < :to GROUP BY status'
        );
        $stmt->execute([':from' => $from, ':to' => $to]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['status']] = (int) $row['total'];
        }
        return $out;
    }

    /** Routes not finished yet, and how many of them carry more than one order. */
    public function activeRoutes(): array
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS active, COALESCE(SUM(n > 1), 0) AS consolidated
               FROM (SELECT r.id, COUNT(ro.order_id) AS n
                       FROM routes r LEFT JOIN route_orders ro ON ro.route_id = r.id
                      WHERE r.status IN ('planned', 'in_progress')
                      GROUP BY r.id) AS x"
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['active' => (int) $row['active'], 'consolidated' => (int) $row['consolidated']];
    }

    /**
     * Completed deliveries grouped by day ('%Y-%m-%d') or month ('%Y-%m').
     * @return array key => count (only keys with deliveries)
     */
    public function deliveries(string $from, string $to, string $format): array
    {
        $format = $format === '%Y-%m' ? '%Y-%m' : '%Y-%m-%d';
        $stmt = $this->db->prepare(
            "SELECT DATE_FORMAT(closed_at, '$format') AS k, COUNT(*) AS total FROM orders
              WHERE status = 'completed' AND closed_at >= :from AND closed_at < :to
              GROUP BY k"
        );
        $stmt->execute([':from' => $from, ':to' => $to]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * Couriers with most completed deliveries in the period. On time =
     * closed by the estimated delivery time (or no estimate given).
     */
    public function topCouriers(string $from, string $to, int $limit): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.name, COUNT(*) AS deliveries,
                    SUM(o.estimated_delivery_at IS NULL OR o.closed_at <= o.estimated_delivery_at) AS on_time
               FROM orders o JOIN users u ON u.id = o.courier_id
              WHERE o.status = 'completed' AND o.closed_at >= :from AND o.closed_at < :to
              GROUP BY u.id, u.name
              ORDER BY deliveries DESC, u.name
              LIMIT :lim"
        );
        $stmt->bindValue(':from', $from);
        $stmt->bindValue(':to', $to);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(function ($r) {
            return ['name' => $r['name'], 'deliveries' => (int) $r['deliveries'], 'on_time' => (int) $r['on_time']];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /* ---------------- money ---------------- */

    /** Payments received in the period: total and the part from RTO fees. */
    public function revenue(string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(amount), 0) AS total,
                    COALESCE(SUM(CASE WHEN type = 'rto_fee' THEN amount END), 0) AS rto
               FROM payments
              WHERE status = 'succeeded' AND paid_at >= :from AND paid_at < :to"
        );
        $stmt->execute([':from' => $from, ':to' => $to]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['total' => (float) $row['total'], 'rto' => (float) $row['rto']];
    }

    /**
     * Orders paid in the period: count, average price and the parts of
     * the price (base fee, distance, weight) — the pricing rule of
     * PricingService with the rates stored in each order.
     */
    public function paidOrders(string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS paid, COALESCE(AVG(price_total), 0) AS avg_price,
                    COALESCE(SUM(fee_base), 0) AS base,
                    COALESCE(SUM(distance_km * rate_km), 0) AS distance,
                    COALESCE(SUM(chargeable_weight_kg * rate_kg), 0) AS weight
               FROM orders WHERE paid_at >= :from AND paid_at < :to'
        );
        $stmt->execute([':from' => $from, ':to' => $to]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'paid'      => (int) $row['paid'],
            'avg_price' => (float) $row['avg_price'],
            'base'      => (float) $row['base'],
            'distance'  => (float) $row['distance'],
            'weight'    => (float) $row['weight'],
        ];
    }

    /** Orders created but not paid yet (status pending). */
    public function awaitingPayment(): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM orders WHERE status = 'pending' AND paid_at IS NULL");
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /** Orders that went to RTO after a re-weighing in the period (WP4). */
    public function rtoOrders(string $from, string $to): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM orders
              WHERE rto_amount_due IS NOT NULL AND reweighed_at >= :from AND reweighed_at < :to'
        );
        $stmt->execute([':from' => $from, ':to' => $to]);
        return (int) $stmt->fetchColumn();
    }

    /** Payments received per month. @return array 'Y-m' => amount */
    public function revenuePerMonth(string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS k, SUM(amount) AS total FROM payments
              WHERE status = 'succeeded' AND paid_at >= :from AND paid_at < :to
              GROUP BY k"
        );
        $stmt->execute([':from' => $from, ':to' => $to]);
        return array_map('floatval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }
}
