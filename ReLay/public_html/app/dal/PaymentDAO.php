<?php
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../models/Payment.php';

/**
 * PaymentDAO — WP1 payments — DAL, PDO prepared statements only.
 *
 * Tables of 01_schema.sql: payments (type 'order' | 'rto_fee') and
 * orders.paid_at. Every change checks the current status in its WHERE,
 * so a payment confirmed twice (return page + reload) is saved once.
 */
class PaymentDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * The order with what the "Confirm and pay" pop-up shows:
     * route, cargo, the rates copied into the order and the totals of its products.
     */
    public function findOrder(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.id, o.client_id, o.status, o.paid_at, o.created_at,
                    o.origin_name, o.origin_lat, o.origin_lng, o.dest_name, o.dest_lat, o.dest_lng,
                    o.distance_km, o.declared_weight_kg, o.volume_m3, o.chargeable_weight_kg,
                    o.fee_base, o.rate_km, o.rate_kg, o.price_total, o.rto_amount_due,
                    o.actual_weight_kg,
                    COALESCE(SUM(op.quantity), 0) AS items
               FROM orders o
               LEFT JOIN order_products op ON op.order_id = o.id
              WHERE o.id = :id
              GROUP BY o.id'
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findById(int $paymentId): ?Payment
    {
        $stmt = $this->db->prepare('SELECT * FROM payments WHERE id = :id');
        $stmt->execute([':id' => $paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? Payment::fromRow($row) : null;
    }

    public function findByGatewayId(string $gatewayPaymentId): ?Payment
    {
        $stmt = $this->db->prepare('SELECT * FROM payments WHERE gateway_payment_id = :gid');
        $stmt->execute([':gid' => $gatewayPaymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? Payment::fromRow($row) : null;
    }

    /** Pending payments of one order and type, newest first. @return Payment[] */
    public function findPending(int $orderId, string $type): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM payments
              WHERE order_id = :id AND type = :type AND status = 'pending'
              ORDER BY id DESC"
        );
        $stmt->execute([':id' => $orderId, ':type' => $type]);
        return array_map([Payment::class, 'fromRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** New pending payment, still without a gateway id. @return int its id */
    public function create(int $orderId, string $type, float $amount, string $currency = 'EUR'): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO payments (order_id, type, status, amount, currency)
             VALUES (:id, :type, 'pending', :amount, :currency)"
        );
        $stmt->execute([':id' => $orderId, ':type' => $type, ':amount' => $amount, ':currency' => $currency]);
        return (int) $this->db->lastInsertId();
    }

    /** Stores what MockGateway answered to init. */
    public function attachGateway(int $paymentId, string $gatewayPaymentId, string $paymentUrl): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE payments SET gateway_payment_id = :gid, payment_url = :url
              WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([':gid' => $gatewayPaymentId, ':url' => $paymentUrl, ':id' => $paymentId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The gateway confirmed the payment. In one transaction:
     * the payment becomes 'succeeded' and, for an 'order' payment,
     * orders.paid_at is filled (the status of the order does not change).
     *
     * @return bool false when it was no longer pending (already confirmed)
     */
    public function markSucceeded(Payment $payment): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE payments SET status = 'succeeded', paid_at = NOW()
                  WHERE id = :id AND status = 'pending'"
            );
            $stmt->execute([':id' => $payment->id]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            if ($payment->type === 'order') {
                $order = $this->db->prepare(
                    'UPDATE orders o
                       JOIN payments p ON p.id = :pid
                        SET o.paid_at = p.paid_at
                      WHERE o.id = :oid AND o.paid_at IS NULL'
                );
                $order->execute([':pid' => $payment->id, ':oid' => $payment->orderId]);
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Pending → 'failed' or 'cancelled'. */
    public function close(int $paymentId, string $status): bool
    {
        if (!in_array($status, ['failed', 'cancelled'], true)) {
            throw new InvalidArgumentException('A payment can only be closed as failed or cancelled.');
        }
        $stmt = $this->db->prepare(
            "UPDATE payments SET status = :status WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([':status' => $status, ':id' => $paymentId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Orders of a client that are waiting for a payment:
     * 'pending' without paid_at (type order) and 'rto_hold' with an
     * rto_fee still to pay (type rto_fee).
     */
    public function findUnpaidByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT o.id AS order_id, o.status, 'order' AS type, o.price_total AS amount,
                    o.declared_weight_kg, o.actual_weight_kg
               FROM orders o
              WHERE o.client_id = :c1 AND o.status = 'pending' AND o.paid_at IS NULL
             UNION ALL
             SELECT o.id, o.status, 'rto_fee', o.rto_amount_due, o.declared_weight_kg, o.actual_weight_kg
               FROM orders o
              WHERE o.client_id = :c2 AND o.status = 'rto_hold' AND o.rto_amount_due IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM payments p
                                 WHERE p.order_id = o.id AND p.type = 'rto_fee' AND p.status = 'succeeded')
             ORDER BY order_id DESC"
        );
        $stmt->execute([':c1' => $clientId, ':c2' => $clientId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['order_id'] = (int) $row['order_id'];
            $row['amount'] = round((float) $row['amount'], 2);
            $row['declared_weight_kg'] = round((float) $row['declared_weight_kg'], 3);
            $row['actual_weight_kg'] = $row['actual_weight_kg'] === null ? null : round((float) $row['actual_weight_kg'], 3);
        }
        return $rows;
    }

    /** Ids of the client's orders that are already paid (paid_at filled). @return int[] */
    public function findPaidOrderIds(int $clientId): array
    {
        $stmt = $this->db->prepare('SELECT id FROM orders WHERE client_id = :c AND paid_at IS NOT NULL');
        $stmt->execute([':c' => $clientId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
