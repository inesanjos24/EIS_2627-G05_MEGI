<?php
require_once __DIR__ . '/AdminDAO.php';

/**
 * ReweightDAO — WP4 re-weighting → Return to Origin (RTO) — DAL, PDO
 * prepared statements only.
 *
 * Uses the tables of 01_schema.sql:
 *   orders    actual_weight_kg, reweighed_at, rto_reason, rto_amount_due,
 *             rto_outcome ('deliver' | 'return'), status 'rto_hold'
 *   payments  type 'rto_fee': the extra amount the client must pay
 *   alerts / alert_recipients  'order_rto': tells the client
 *
 * Every change checks the current status in its WHERE, so a second
 * click (or a second courier) can't apply it twice.
 */
class ReweightDAO extends AdminDAO
{
    /** The order with what WP4 needs, or null. */
    public function findOrder(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, client_id, courier_id, status, distance_km, declared_weight_kg, volume_m3,
                    fee_base, rate_km, rate_kg, price_total, actual_weight_kg, reweighed_at,
                    rto_reason, rto_amount_due, rto_outcome
               FROM orders WHERE id = :id'
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Latest rto_fee payment of the order, or null. */
    public function findRtoPayment(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, status, amount, payment_url, created_at, paid_at
               FROM payments
              WHERE order_id = :id AND type = 'rto_fee'
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Weight confirmed (not heavier): only the measure is stored and the
     * delivery goes on. @return bool false when the order changed meanwhile
     */
    public function saveConfirmed(int $orderId, float $actualKg): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET actual_weight_kg = :kg, reweighed_at = NOW()
              WHERE id = :id AND status IN ('initiated', 'in_progress') AND reweighed_at IS NULL"
        );
        $stmt->execute([':kg' => $actualKg, ':id' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Heavier: in one transaction the order goes to rto_hold, the rto_fee
     * payment is created (pending, the client pays it through
     * PaymentService) and the client gets an 'order_rto' alert.
     *
     * @return int|null id of the payment; null when the order changed meanwhile
     */
    public function saveRto(int $orderId, int $clientId, float $actualKg, string $reason, float $amountDue): ?int
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE orders
                    SET actual_weight_kg = :kg, reweighed_at = NOW(), rto_reason = :reason,
                        rto_amount_due = :amount, status = 'rto_hold'
                  WHERE id = :id AND status IN ('initiated', 'in_progress') AND reweighed_at IS NULL"
            );
            $stmt->execute([':kg' => $actualKg, ':reason' => $reason, ':amount' => $amountDue, ':id' => $orderId]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return null;
            }

            $pay = $this->db->prepare(
                "INSERT INTO payments (order_id, type, status, amount) VALUES (:id, 'rto_fee', 'pending', :amount)"
            );
            $pay->execute([':id' => $orderId, ':amount' => $amountDue]);
            $paymentId = (int) $this->db->lastInsertId();

            $alert = $this->db->prepare(
                "INSERT INTO alerts (alert_type, order_id, message) VALUES ('order_rto', :id, :message)"
            );
            $alert->execute([
                ':id'      => $orderId,
                ':message' => sprintf('Order #%d is on hold: %s Amount due: €%.2f.', $orderId, $reason, $amountDue),
            ]);
            $to = $this->db->prepare('INSERT INTO alert_recipients (alert_id, user_id) VALUES (:alert, :user)');
            $to->execute([':alert' => (int) $this->db->lastInsertId(), ':user' => $clientId]);

            $this->db->commit();
            return $paymentId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * After the client paid: the order leaves rto_hold with the client's
     * choice. Only works while an rto_fee payment of the order succeeded.
     * @return bool false when the order is not on hold or not paid
     */
    public function release(int $orderId, string $outcome): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders SET rto_outcome = :outcome, status = 'in_progress'
              WHERE id = :id AND status = 'rto_hold'
                AND EXISTS (SELECT 1 FROM payments p
                             WHERE p.order_id = orders.id AND p.type = 'rto_fee' AND p.status = 'succeeded')"
        );
        $stmt->execute([':outcome' => $outcome, ':id' => $orderId]);
        return $stmt->rowCount() === 1;
    }
}
