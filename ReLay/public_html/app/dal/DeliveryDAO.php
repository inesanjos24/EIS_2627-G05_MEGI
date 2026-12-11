<?php
require_once __DIR__ . '/../core/Database.php';

/**
 * DeliveryDAO
 * Deliveries of a route (DAL, PDO prepared statements only)
 *
 * Tables: proofs_of_delivery (e-POD: signature or photo + where and when),
 * delivery_attempts (failed attempts, at most 2 per order), orders and routes.
 *
 * A stop can be closed only while it is in the courier's route that is
 * 'in_progress' and the order itself is 'in_progress'.
 */
class DeliveryDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /* transaction (used by DeliveryService) */
    public function begin(): void    { $this->db->beginTransaction(); }
    public function commit(): void   { $this->db->commit(); }
    public function rollBack(): void { if ($this->db->inTransaction()) { $this->db->rollBack(); } }

    /**
     * The order inside the running route of this courier, locked until the
     * end of the transaction (FOR UPDATE), or null.
     */
    public function lockStop(int $orderId, int $courierId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT o.id, o.status, o.client_id, r.id AS route_id
               FROM orders o
               JOIN route_orders ro ON ro.order_id = o.id
               JOIN routes r ON r.id = ro.route_id
              WHERE o.id = :order
                AND o.courier_id = :courier
                AND r.courier_id = :courier2
                AND r.status = 'in_progress'
              FOR UPDATE"
        );
        $stmt->execute([':order' => $orderId, ':courier' => $courierId, ':courier2' => $courierId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Number of failed attempts the order already has (0, 1 or 2). */
    public function countAttempts(int $orderId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM delivery_attempts WHERE order_id = :order');
        $stmt->execute([':order' => $orderId]);
        return (int) $stmt->fetchColumn();
    }

    public function insertAttempt(int $orderId, int $routeId, int $courierId, int $number, string $reason): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO delivery_attempts (order_id, route_id, courier_id, attempt_number, reason)
             VALUES (:order, :route, :courier, :number, :reason)'
        );
        $stmt->execute([':order' => $orderId, ':route' => $routeId, ':courier' => $courierId,
                        ':number' => $number, ':reason' => $reason]);
    }

    /** The e-POD. Its coordinates become the courier's last known location (WP3). */
    public function insertProof(int $orderId, int $courierId, string $type, ?string $signature,
                                ?string $photo, float $lat, float $lng): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO proofs_of_delivery (order_id, courier_id, pod_type, signature_file, photo_file, latitude, longitude)
             VALUES (:order, :courier, :type, :signature, :photo, :lat, :lng)'
        );
        $stmt->execute([':order' => $orderId, ':courier' => $courierId, ':type' => $type,
                        ':signature' => $signature, ':photo' => $photo, ':lat' => $lat, ':lng' => $lng]);
    }

    /** Delivered: the order is closed as 'completed'. */
    public function completeOrder(int $orderId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET status = 'completed', closed_at = NOW() WHERE id = :order"
        );
        $stmt->execute([':order' => $orderId]);
    }

    /** 1st failed attempt: back to the list of available orders, without a courier. */
    public function releaseOrder(int $orderId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
                SET status = 'pending', courier_id = NULL, vehicle_id = NULL,
                    assigned_at = NULL, started_at = NULL
              WHERE id = :order"
        );
        $stmt->execute([':order' => $orderId]);
    }

    /** 2nd failed attempt: the order is cancelled (the client collects it at a pickup point). */
    public function cancelOrder(int $orderId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET status = 'cancelled', closed_at = NOW() WHERE id = :order"
        );
        $stmt->execute([':order' => $orderId]);
    }

    /** Stops of the route still to deliver (orders still 'in_progress' with this courier). */
    public function countOpenStops(int $routeId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*)
               FROM route_orders ro
               JOIN routes r ON r.id = ro.route_id
               JOIN orders o ON o.id = ro.order_id
              WHERE ro.route_id = :route
                AND o.status = 'in_progress'
                AND o.courier_id = r.courier_id"
        );
        $stmt->execute([':route' => $routeId]);
        return (int) $stmt->fetchColumn();
    }

    public function completeRoute(int $routeId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE routes SET status = 'completed', completed_at = NOW() WHERE id = :route"
        );
        $stmt->execute([':route' => $routeId]);
    }

    /* Completed orders page (history of the courier) */

    // orders the courier closed: delivered, cancelled after 2 attempts or returned
    private const CLOSED = "o.courier_id = :courier AND o.status IN ('completed', 'cancelled', 'returned')";

    /** Closed orders of the courier, newest first, with client, vehicle and e-POD. */
    public function findClosedByCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.id, o.status, o.created_at, o.closed_at,
                    o.origin_name, o.origin_lat, o.origin_lng, o.dest_name, o.dest_lat, o.dest_lng,
                    o.distance_km, COALESCE(o.actual_weight_kg, o.declared_weight_kg) AS weight_kg, o.volume_m3,
                    c.name AS client_name, vt.name AS vehicle_type, v.license_plate,
                    pod.pod_type, pod.submitted_at AS pod_at, pod.signature_file, pod.photo_file
               FROM orders o
               JOIN users c ON c.id = o.client_id
               LEFT JOIN vehicles v ON v.id = o.vehicle_id
               LEFT JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
               LEFT JOIN proofs_of_delivery pod ON pod.order_id = o.id
              WHERE ' . self::CLOSED . '
              ORDER BY o.closed_at DESC, o.id DESC'
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll();
    }

    /** Products of those orders: order id => [rows]. */
    public function findClosedProducts(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT op.order_id, op.quantity, p.ref, p.description, cat.name AS category, p.weight_kg, p.volume_m3
               FROM order_products op
               JOIN orders o ON o.id = op.order_id
               JOIN products p ON p.id = op.product_id
               JOIN product_categories cat ON cat.id = p.category_id
              WHERE ' . self::CLOSED . '
              ORDER BY op.order_id, p.ref'
        );
        $stmt->execute([':courier' => $courierId]);
        $products = [];
        foreach ($stmt->fetchAll() as $row) {
            $products[(int) $row['order_id']][] = $row;
        }
        return $products;
    }

    /** Failed attempts this courier recorded (all time). */
    public function countFailedByCourier(int $courierId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM delivery_attempts WHERE courier_id = :courier');
        $stmt->execute([':courier' => $courierId]);
        return (int) $stmt->fetchColumn();
    }

    /** The e-POD of an order, only if this courier submitted it. */
    public function findProof(int $orderId, int $courierId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT order_id, pod_type, signature_file, photo_file
               FROM proofs_of_delivery
              WHERE order_id = :order AND courier_id = :courier'
        );
        $stmt->execute([':order' => $orderId, ':courier' => $courierId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
    
}