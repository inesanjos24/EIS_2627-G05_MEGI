<?php
require_once __DIR__ . '/../core/Database.php';

class LocationRequestDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** The order with who owns it and who carries it, or null. */
    public function findOrder(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT o.id, o.client_id, o.courier_id, o.status, c.name AS courier_name
               FROM orders o
               LEFT JOIN users c ON c.id = o.courier_id
              WHERE o.id = :id"
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** The newest request of an order, answered or not, or null. */
    public function latestForOrder(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, order_id, requested_at, courier_lat, courier_lng, place, answered_at
               FROM location_requests
              WHERE order_id = :id
              ORDER BY id DESC
              LIMIT 1"
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** One request, in the same columns as latestForOrder(). */
    public function get(int $requestId): array
    {
        $stmt = $this->db->prepare(
            "SELECT id, order_id, requested_at, courier_lat, courier_lng, place, answered_at
               FROM location_requests WHERE id = :id"
        );
        $stmt->execute([':id' => $requestId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** One request with its order's courier and status, or null. */
    public function find(int $requestId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT lr.id, lr.order_id, lr.requested_at, lr.answered_at, o.courier_id, o.status
               FROM location_requests lr
               JOIN orders o ON o.id = lr.order_id
              WHERE lr.id = :id"
        );
        $stmt->execute([':id' => $requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Requests still waiting for this courier, oldest first (orders in progress only). */
    public function pendingForCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            "SELECT lr.id, lr.order_id, lr.requested_at, u.name AS client_name, o.dest_name
               FROM location_requests lr
               JOIN orders o ON o.id = lr.order_id
               JOIN users u ON u.id = lr.requested_by
              WHERE o.courier_id = :courier AND o.status = 'in_progress' AND lr.answered_at IS NULL
              ORDER BY lr.id"
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function create(int $orderId, int $userId): int
    {
        $stmt = $this->db->prepare("INSERT INTO location_requests (order_id, requested_by) VALUES (:order, :user)");
        $stmt->execute([':order' => $orderId, ':user' => $userId]);
        return (int) $this->db->lastInsertId();
    }

    /** Writes the courier's answer; false if someone answered it first. */
    public function answer(int $requestId, float $lat, float $lng, ?string $place): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE location_requests
                SET courier_lat = :lat, courier_lng = :lng, place = :place, answered_at = NOW()
              WHERE id = :id AND answered_at IS NULL"
        );
        $stmt->execute([':lat' => $lat, ':lng' => $lng, ':place' => $place, ':id' => $requestId]);
        return $stmt->rowCount() === 1;
    }
}
