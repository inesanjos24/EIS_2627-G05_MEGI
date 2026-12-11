<?php
require_once __DIR__ . '/../core/Database.php';

/**
 * RouteDAO
 * WP2 route pooling (DAL, PDO prepared statements only)
 *
 * Tables: orders, routes (one trip of a courier with one vehicle) and
 * route_orders (the orders of a route, with stop_number = delivery order).
 *
 * An order can go into a route when it is
 *   - paid and still without a courier (status 'pending', paid_at filled), or
 *   - already accepted by this courier in the dispatch (status 'initiated')
 *     and not yet in a planned or running route.
 */
class RouteDAO
{
    private PDO $db;

    // the WHERE of "this order can go into a route of courier :courier"
    private const AVAILABLE = "
        (   (o.status = 'pending' AND o.paid_at IS NOT NULL AND o.courier_id IS NULL)
         OR (o.status = 'initiated' AND o.courier_id = :courier
             AND NOT EXISTS (SELECT 1 FROM route_orders ro
                               JOIN routes r ON r.id = ro.route_id
                              WHERE ro.order_id = o.id
                                AND r.status IN ('planned', 'in_progress'))))";

    private const ORDER_COLUMNS = "
        o.id, o.status, o.courier_id,
        o.origin_name, o.origin_lat, o.origin_lng,
        o.dest_name, o.dest_lat, o.dest_lng,
        o.distance_km, COALESCE(o.actual_weight_kg, o.declared_weight_kg) AS weight_kg,
        o.volume_m3, o.price_total, o.paid_at,
        (SELECT COALESCE(SUM(op.quantity), 0) FROM order_products op WHERE op.order_id = o.id) AS items,
        (SELECT u.name FROM users u WHERE u.id = o.client_id) AS client_name,
        (SELECT COUNT(*) FROM delivery_attempts a WHERE a.order_id = o.id) AS attempts";
    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /* transaction (used by RouteService::create)*/
    public function begin(): void    { $this->db->beginTransaction(); }
    public function commit(): void   { $this->db->commit(); }
    public function rollBack(): void { if ($this->db->inTransaction()) { $this->db->rollBack(); } }

    /** Orders the courier can put into a route, oldest payment first. */
    public function findAvailable(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE ' . self::AVAILABLE . '
              ORDER BY o.paid_at, o.id'
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll();
    }

    /**
     * The chosen orders that are still available, LOCKED until the end of the
     * transaction (FOR UPDATE): another courier can't take them meanwhile.
     * @param int[] $orderIds
     */
    public function lockAvailable(array $orderIds, int $courierId): array
    {
        $marks = [];
        $params = [':courier' => $courierId];
        foreach (array_values($orderIds) as $i => $id) {
            $marks[] = ':id' . $i;
            $params[':id' . $i] = $id;
        }
        $stmt = $this->db->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
               FROM orders o
              WHERE o.id IN (' . implode(', ', $marks) . ')
                AND ' . self::AVAILABLE . '
                FOR UPDATE'
        );
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** The courier's planned or running route (null if none). */
    public function findActiveRoute(int $courierId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT r.id, r.status, r.total_weight_kg, r.total_vol_m3, r.distance_km,
                    r.created_at, r.started_at,
                    v.id AS vehicle_id, v.license_plate, t.name AS type_name,
                    t.limit_weight_kg, t.limit_vol_m3
               FROM routes r
               JOIN vehicles v      ON v.id = r.vehicle_id
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
              WHERE r.courier_id = :courier AND r.status IN ('planned', 'in_progress')
              ORDER BY r.id DESC
              LIMIT 1"
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetch() ?: null;
    }

    /** The stops of a route, in delivery order. */
    public function findStops(int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ro.stop_number, ' . self::ORDER_COLUMNS . '
               FROM route_orders ro
               JOIN orders o ON o.id = ro.order_id
              WHERE ro.route_id = :route
              ORDER BY ro.stop_number'
        );
        $stmt->execute([':route' => $routeId]);
        return $stmt->fetchAll();
    }

    /** @return int id of the new route ('planned') */
    public function insertRoute(int $courierId, int $vehicleId, float $kg, float $m3, ?float $km): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO routes (courier_id, vehicle_id, status, total_weight_kg, total_vol_m3, distance_km)
             VALUES (:courier, :vehicle, 'planned', :kg, :m3, :km)"
        );
        $stmt->execute([':courier' => $courierId, ':vehicle' => $vehicleId,
                        ':kg' => $kg, ':m3' => $m3, ':km' => $km]);
        return (int) $this->db->lastInsertId();
    }

    public function insertStop(int $routeId, int $orderId, int $stopNumber): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO route_orders (route_id, order_id, stop_number) VALUES (:route, :order, :stop)'
        );
        $stmt->execute([':route' => $routeId, ':order' => $orderId, ':stop' => $stopNumber]);
    }

    /** The order now belongs to this courier and vehicle ('initiated'). */
    public function assignOrder(int $orderId, int $courierId, int $vehicleId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
                SET courier_id = :courier, vehicle_id = :vehicle,
                    assigned_at = COALESCE(assigned_at, NOW()), status = 'initiated'
              WHERE id = :id"
        );
        $stmt->execute([':courier' => $courierId, ':vehicle' => $vehicleId, ':id' => $orderId]);
    }

    /** Starts the route: route and its orders go to 'in_progress'. */
    public function startRoute(int $routeId): void
    {
        $route = $this->db->prepare(
            "UPDATE routes SET status = 'in_progress', started_at = NOW()
              WHERE id = :id AND status = 'planned'"
        );
        $route->execute([':id' => $routeId]);

        $orders = $this->db->prepare(
            "UPDATE orders o
               JOIN route_orders ro ON ro.order_id = o.id
                SET o.status = 'in_progress', o.started_at = NOW()
              WHERE ro.route_id = :id AND o.status = 'initiated'"
        );
        $orders->execute([':id' => $routeId]);
    }
}