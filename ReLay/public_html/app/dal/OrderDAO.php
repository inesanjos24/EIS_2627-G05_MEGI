<?php
require_once __DIR__ . '/../core/Database.php';

class OrderDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * @return array ref => ['id', 'ref', 'description', 'weight_kg', 'volume_m3']
     */
    public function findClientProducts(int $clientId, array $refs): array
    {
        if (!$refs) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($refs), '?'));
        $stmt = $this->db->prepare(
            "SELECT id, ref, description, weight_kg, volume_m3
               FROM products
              WHERE client_id = ? AND deleted_at IS NULL AND ref IN ($marks)"
        );
        $stmt->execute(array_merge([$clientId], array_values($refs)));
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[$row['ref']] = $row;
        }
        return $found;
    }

    /** Orders of a client, newest first, with courier, vehicle and e-POD type. */
    public function findByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT o.id, o.status, o.paid_at, o.origin_name, o.origin_lat, o.origin_lng,
                    o.dest_name, o.dest_lat, o.dest_lng, o.declared_weight_kg, o.actual_weight_kg,
                    o.rto_amount_due, o.created_at, o.updated_at, o.closed_at, o.estimated_delivery_at,
                    c.name AS courier_name, vt.name AS vehicle_type, v.license_plate, pod.pod_type
               FROM orders o
               LEFT JOIN users c ON c.id = o.courier_id
               LEFT JOIN vehicles v ON v.id = o.vehicle_id
               LEFT JOIN vehicle_types vt ON vt.id = v.vehicle_type_id
               LEFT JOIN proofs_of_delivery pod ON pod.order_id = o.id
              WHERE o.client_id = :client
              ORDER BY o.created_at DESC, o.id DESC"
        );
        $stmt->execute([':client' => $clientId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array order id => [['ref' => 'P-002', 'qty' => 1], …] */
    public function findItemsByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT op.order_id, p.ref, op.quantity
               FROM order_products op
               JOIN products p ON p.id = op.product_id
               JOIN orders o ON o.id = op.order_id
              WHERE o.client_id = :client
              ORDER BY op.order_id, p.ref"
        );
        $stmt->execute([':client' => $clientId]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[(int) $row['order_id']][] = ['ref' => $row['ref'], 'qty' => (int) $row['quantity']];
        }
        return $items;
    }

    /** Failed delivery attempts of the client's orders, by order. */
    public function findAttemptsByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT a.order_id, a.attempt_number, a.reason, a.attempted_at
               FROM delivery_attempts a
               JOIN orders o ON o.id = a.order_id
              WHERE o.client_id = :client
              ORDER BY a.order_id, a.attempt_number"
        );
        $stmt->execute([':client' => $clientId]);
        $attempts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $attempts[(int) $row['order_id']][] = $row;
        }
        return $attempts;
    }

    /** Last location each courier shared with the client (answered requests). */
    public function findLastLocationsByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT lr.order_id, lr.courier_lat, lr.courier_lng, lr.place, lr.answered_at
               FROM location_requests lr
               JOIN orders o ON o.id = lr.order_id
              WHERE o.client_id = :client AND lr.answered_at IS NOT NULL
              ORDER BY lr.answered_at"
        );
        $stmt->execute([':client' => $clientId]);
        $last = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $last[(int) $row['order_id']] = $row;   // the latest one wins
        }
        return $last;
    }

    /**
     * Saves the order and its products in one transaction.
     * @param array $lines  [['product_id' => 3, 'quantity' => 2], …]
     * @return int id of the new order
     */
    public function create(array $order, array $lines): int
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO orders (client_id, status, origin_name, origin_lat, origin_lng,
                                     dest_name, dest_lat, dest_lng, distance_km,
                                     declared_weight_kg, volume_m3, chargeable_weight_kg,
                                     fee_base, rate_km, rate_kg, price_total)
                 VALUES (:client_id, 'pending', :origin_name, :origin_lat, :origin_lng,
                         :dest_name, :dest_lat, :dest_lng, :distance_km,
                         :declared_weight_kg, :volume_m3, :chargeable_weight_kg,
                         :fee_base, :rate_km, :rate_kg, :price_total)"
            );
            $values = [];
            foreach ($order as $key => $value) {
                $values[':' . $key] = $value;
            }
            $stmt->execute($values);
            $orderId = (int) $this->db->lastInsertId();

            $line = $this->db->prepare(
                'INSERT INTO order_products (order_id, product_id, quantity) VALUES (:order, :product, :qty)'
            );
            foreach ($lines as $l) {
                $line->execute([':order' => $orderId, ':product' => $l['product_id'], ':qty' => $l['quantity']]);
            }
            $this->db->commit();
            return $orderId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
