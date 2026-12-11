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
}