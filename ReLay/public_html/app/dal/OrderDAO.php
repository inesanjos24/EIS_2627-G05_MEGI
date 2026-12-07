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
