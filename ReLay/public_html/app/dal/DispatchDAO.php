<?php
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../models/DispatchProposal.php';

/**
 * DispatchDAO — WP3 dispatch queue — DAL, PDO prepared statements only.
 *
 * Tables of 01_schema.sql: dispatch_proposals (one row per offer),
 * orders (paid_at, courier_id, status), users, vehicles,
 * proofs_of_delivery (the courier's last drop-off = his location).
 *
 * The service runs offer / accept in transactions with SELECT … FOR
 * UPDATE on the order and on the courier, so two requests at the same
 * moment can't give the same order to two couriers, nor two orders to
 * the same courier at once.
 */
class DispatchDAO
{
    private const PROPOSAL_COLUMNS =
        'p.id, p.order_id, p.courier_id, p.status, p.distance_km, p.created_at, p.expires_at, p.responded_at,
         GREATEST(TIMESTAMPDIFF(SECOND, NOW(), p.expires_at), 0) AS seconds_left';

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    public function begin(): void
    {
        $this->db->beginTransaction();
    }

    public function commit(): void
    {
        $this->db->commit();
    }

    public function rollBack(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    /** Proposals whose 60 s ended, or whose order was taken or cancelled meanwhile → expired. @return int how many */
    public function expireOverdue(): int
    {
        $stmt = $this->db->prepare(
            "UPDATE dispatch_proposals SET status = 'expired'
              WHERE status = 'pending' AND expires_at <= NOW()"
        );
        $stmt->execute();
        $count = $stmt->rowCount();

        // the order was taken meanwhile (e.g. put into a route on Available orders, WP2) or cancelled
        $taken = $this->db->prepare(
            "UPDATE dispatch_proposals p
               JOIN orders o ON o.id = p.order_id
                SET p.status = 'expired'
              WHERE p.status = 'pending'
                AND (o.status <> 'pending' OR o.paid_at IS NULL OR o.courier_id IS NOT NULL)"
        );
        $taken->execute();
        return $count + $taken->rowCount();
    }

    /**
     * Paid orders still without a courier and without an open proposal,
     * oldest payment first. "Pending" + paid_at = waiting for a courier (WP1).
     */
    public function waitingOrders(int $limit): array
    {
        $stmt = $this->db->prepare(
            "SELECT o.id
               FROM orders o
              WHERE o.status = 'pending' AND o.paid_at IS NOT NULL AND o.courier_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM dispatch_proposals p
                                 WHERE p.order_id = o.id AND p.status = 'pending' AND p.expires_at > NOW())
              ORDER BY o.paid_at, o.id
              LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** The order, locked until the end of the transaction. */
    public function lockOrder(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, client_id, status, paid_at, courier_id, origin_name, origin_lat, origin_lng,
                    declared_weight_kg, volume_m3
               FROM orders WHERE id = :id FOR UPDATE'
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** The courier's row locked (so he gets one proposal at a time). */
    public function lockCourier(int $courierId): void
    {
        $this->db->prepare('SELECT id FROM users WHERE id = :id FOR UPDATE')->execute([':id' => $courierId]);
    }

    /** Open (pending, not expired) proposal of an order, or of a courier. */
    public function openProposal(?int $orderId, ?int $courierId): ?DispatchProposal
    {
        $where = $orderId !== null ? 'p.order_id = :id' : 'p.courier_id = :id';
        $stmt = $this->db->prepare(
            'SELECT ' . self::PROPOSAL_COLUMNS . "
               FROM dispatch_proposals p
              WHERE $where AND p.status = 'pending' AND p.expires_at > NOW()
              ORDER BY p.created_at, p.id
              LIMIT 1"
        );
        $stmt->execute([':id' => $orderId ?? $courierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? DispatchProposal::fromRow($row) : null;
    }

    /**
     * Couriers who can take the order now: active account, an approved
     * vehicle with insurance and inspection valid today that carries the
     * order (the vehicle in use; if none is marked in use, any approved
     * one), never offered this order before and without an open proposal.
     * Each row has the places that tell where the courier is.
     */
    public function candidates(int $orderId, float $weightKg, float $volumeM3): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.id AS courier_id, u.name AS courier_name,
                    v.id AS vehicle_id, v.license_plate, t.name AS vehicle_type, v.is_active,
                    (SELECT p.latitude  FROM proofs_of_delivery p WHERE p.courier_id = u.id
                      ORDER BY p.submitted_at DESC, p.id DESC LIMIT 1) AS pod_lat,
                    (SELECT p.longitude FROM proofs_of_delivery p WHERE p.courier_id = u.id
                      ORDER BY p.submitted_at DESC, p.id DESC LIMIT 1) AS pod_lng,
                    (SELECT o.dest_lat FROM orders o WHERE o.courier_id = u.id AND o.status = 'completed'
                      ORDER BY o.closed_at DESC, o.id DESC LIMIT 1) AS done_lat,
                    (SELECT o.dest_lng FROM orders o WHERE o.courier_id = u.id AND o.status = 'completed'
                      ORDER BY o.closed_at DESC, o.id DESC LIMIT 1) AS done_lng
               FROM users u
               JOIN vehicles v ON v.courier_id = u.id
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
              WHERE u.role = 'courier' AND u.status = 'active'
                AND v.status = 'approved'
                AND v.insurance_expiry_date >= CURDATE() AND v.inspection_expiry_date >= CURDATE()
                AND v.max_weight_kg >= :kg AND v.max_vol_m3 >= :m3
                AND (v.is_active = 1 OR NOT EXISTS (
                       SELECT 1 FROM vehicles va WHERE va.courier_id = u.id AND va.is_active = 1))
                AND NOT EXISTS (SELECT 1 FROM dispatch_proposals d
                                 WHERE d.order_id = :order_id AND d.courier_id = u.id)
                AND NOT EXISTS (SELECT 1 FROM dispatch_proposals d
                                 WHERE d.courier_id = u.id AND d.status = 'pending' AND d.expires_at > NOW())
                AND NOT EXISTS (SELECT 1 FROM routes r
                                 WHERE r.courier_id = u.id AND r.status IN ('planned', 'in_progress'))
              ORDER BY u.id, v.is_active DESC, v.max_weight_kg, v.id"
        );
        $stmt->execute([':kg' => $weightKg, ':m3' => $volumeM3, ':order_id' => $orderId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** New proposal open for $seconds seconds (MySQL clock, the same one that expires it). */
    public function createProposal(int $orderId, int $courierId, float $km, int $seconds): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO dispatch_proposals (order_id, courier_id, status, distance_km, created_at, expires_at)
             VALUES (:order_id, :courier, 'pending', :km, NOW(), NOW() + INTERVAL :seconds SECOND)"
        );
        $stmt->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $stmt->bindValue(':courier', $courierId, PDO::PARAM_INT);
        $stmt->bindValue(':km', round($km, 2));
        $stmt->bindValue(':seconds', $seconds, PDO::PARAM_INT);
        $stmt->execute();
        return (int) $this->db->lastInsertId();
    }

    /** The courier's open proposal with what the pop-up shows about the order. */
    public function openProposalWithOrder(int $courierId): ?DispatchProposal
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::PROPOSAL_COLUMNS . ",
                    o.origin_name, o.origin_lat, o.origin_lng, o.dest_name, o.dest_lat, o.dest_lng,
                    o.distance_km AS route_km, o.declared_weight_kg, o.volume_m3, o.paid_at,
                    (SELECT COALESCE(SUM(op.quantity), 0) FROM order_products op WHERE op.order_id = o.id) AS items
               FROM dispatch_proposals p
               JOIN orders o ON o.id = p.order_id
              WHERE p.courier_id = :courier AND p.status = 'pending' AND p.expires_at > NOW()
                AND o.status = 'pending' AND o.paid_at IS NOT NULL AND o.courier_id IS NULL
              ORDER BY p.created_at, p.id
              LIMIT 1"
        );
        $stmt->execute([':courier' => $courierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? DispatchProposal::fromRow($row) : null;
    }

    /** One proposal locked until the end of the transaction. */
    public function lockProposal(int $id): ?DispatchProposal
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::PROPOSAL_COLUMNS . ' FROM dispatch_proposals p WHERE p.id = :id FOR UPDATE'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? DispatchProposal::fromRow($row) : null;
    }

    /** pending → accepted | declined | expired (only while still pending). */
    public function closeProposal(int $id, string $status): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE dispatch_proposals
                SET status = :status,
                    responded_at = IF(:answered = 1, NOW(), NULL)
              WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute([':status' => $status, ':answered' => $status === 'expired' ? 0 : 1, ':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /** The courier's vehicle for the order (same rules as candidates()), or null. */
    public function vehicleFor(int $courierId, float $weightKg, float $volumeM3): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT v.id, v.license_plate, t.name AS type
               FROM vehicles v
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
              WHERE v.courier_id = :courier AND v.status = 'approved'
                AND v.insurance_expiry_date >= CURDATE() AND v.inspection_expiry_date >= CURDATE()
                AND v.max_weight_kg >= :kg AND v.max_vol_m3 >= :m3
                AND (v.is_active = 1 OR NOT EXISTS (
                       SELECT 1 FROM vehicles va WHERE va.courier_id = v.courier_id AND va.is_active = 1))
              ORDER BY v.is_active DESC, v.max_weight_kg, v.id
              LIMIT 1"
        );
        $stmt->execute([':courier' => $courierId, ':kg' => $weightKg, ':m3' => $volumeM3]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * The order goes to the courier: Initiated, with his vehicle.
     * @return bool false when it was taken or changed meanwhile
     */
    public function assignOrder(int $orderId, int $courierId, int $vehicleId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
                SET status = 'initiated', courier_id = :courier, vehicle_id = :vehicle, assigned_at = NOW()
              WHERE id = :id AND status = 'pending' AND paid_at IS NOT NULL AND courier_id IS NULL"
        );
        $stmt->execute([':courier' => $courierId, ':vehicle' => $vehicleId, ':id' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    /** Every proposal of an order, in the order they were made (staff, admin). */
    public function proposalsOf(int $orderId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::PROPOSAL_COLUMNS . ', u.name AS courier_name
               FROM dispatch_proposals p
               JOIN users u ON u.id = p.courier_id
              WHERE p.order_id = :id
              ORDER BY p.created_at, p.id'
        );
        $stmt->execute([':id' => $orderId]);
        return array_map([DispatchProposal::class, 'fromRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Client, status, payment and courier of an order (who may see its dispatch). */
    public function orderSummary(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.id, o.client_id, o.status, o.paid_at, o.courier_id, o.assigned_at, u.name AS courier_name
               FROM orders o
               LEFT JOIN users u ON u.id = o.courier_id
              WHERE o.id = :id'
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
