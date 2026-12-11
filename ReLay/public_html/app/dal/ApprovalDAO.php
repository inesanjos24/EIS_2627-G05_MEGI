<?php
require_once __DIR__ . '/../core/Database.php';

/**
 * ApprovalDAO — what staff validates: couriers (account and documents)
 * and vehicles (new vehicles and new certificates) — DAL, PDO prepared
 * statements only.
 *
 * Tables of 01_schema.sql: users, courier_documents, vehicles,
 * vehicle_types, vehicle_documents (and dispatch_proposals when a
 * courier is deactivated).
 *
 * Every change checks the current status in its WHERE, so two staff
 * members clicking at the same time can't apply it twice.
 */
class ApprovalDAO
{
    private const VEHICLE_COLUMNS =
        'v.id, v.license_plate, t.name AS type, v.model, v.status, s.label AS status_label,
         v.max_weight_kg, v.max_vol_m3, v.insurance_expiry_date, v.insurance_doc,
         v.inspection_expiry_date, v.inspection_doc, v.is_active, v.created_at, v.reviewed_at,
         c.id AS courier_id, c.name AS courier_name, c.status AS courier_status';

    private const VEHICLE_JOINS =
        'FROM vehicles v
         JOIN vehicle_types t ON t.id = v.vehicle_type_id
         JOIN vehicle_statuses s ON s.code = v.status
         JOIN users c ON c.id = v.courier_id';

    private const DOC_TYPES = ['insurance', 'inspection'];

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /* =================== couriers =================== */

    /** Cards of Courier management (the "pending" card is counted by the service). */
    public function courierCounts(): array
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(u.status = 'active'), 0)   AS active,
                    COALESCE(SUM(u.status = 'inactive'), 0) AS inactive,
                    COALESCE(SUM(u.status = 'active' AND NOT EXISTS (
                        SELECT 1 FROM vehicles v WHERE v.courier_id = u.id AND v.status = 'approved')), 0) AS without_vehicles
               FROM users u
              WHERE u.role = 'courier'"
        );
        $stmt->execute();
        return array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** "Couriers pending validation": new courier accounts, oldest first. */
    public function pendingAccounts(): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.id, u.name, u.nif, u.email, u.phone, u.status, u.created_at, u.validated_at,
                    u.created_at AS requested_at
               FROM users u
              WHERE u.role = 'courier' AND u.status = 'pending'
              ORDER BY u.created_at, u.id"
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * "Updated documents pending validation": new ID documents / driving
     * licences sent by active couriers, oldest first.
     */
    public function pendingCourierDocuments(): array
    {
        $stmt = $this->db->prepare(
            "SELECT d.id, d.courier_id, d.doc_type, d.doc_number, d.expiry_date, d.doc_file, d.status,
                    d.submitted_at, d.reviewed_at, d.review_note, u.name AS courier_name
               FROM courier_documents d
               JOIN users u ON u.id = d.courier_id
              WHERE d.status = 'pending' AND u.role = 'courier' AND u.status = 'active'
              ORDER BY d.submitted_at, d.id"
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Documents of some couriers, newest first.
     * @return array<int, array> courier id → rows
     */
    public function documentsOf(array $courierIds): array
    {
        $out = array_fill_keys(array_map('intval', $courierIds), []);
        if (!$courierIds) {
            return $out;
        }
        $in = implode(', ', array_fill(0, count($courierIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT id, courier_id, doc_type, doc_number, expiry_date, doc_file, status,
                    submitted_at, reviewed_at, review_note
               FROM courier_documents
              WHERE courier_id IN ($in)
              ORDER BY submitted_at DESC, id DESC"
        );
        $stmt->execute(array_values(array_map('intval', $courierIds)));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['courier_id']][] = $row;
        }
        return $out;
    }

    /**
     * "All couriers": one page, alphabetical.
     * @param string[] $statuses
     * @return array{items: array, total: int}
     */
    public function findCouriers(array $statuses, int $limit, int $offset): array
    {
        $in = implode(', ', array_fill(0, count($statuses), '?'));
        $count = $this->db->prepare("SELECT COUNT(*) FROM users WHERE role = 'courier' AND status IN ($in)");
        $count->execute(array_values($statuses));

        $stmt = $this->db->prepare(
            "SELECT u.id, u.name, u.email, u.phone, u.status, u.created_at, u.validated_at, u.status_since,
                    (SELECT COUNT(*) FROM vehicles v WHERE v.courier_id = u.id AND v.status = 'approved') AS approved_vehicles
               FROM users u
              WHERE u.role = 'courier' AND u.status IN ($in)
              ORDER BY u.name, u.id
              LIMIT ? OFFSET ?"
        );
        $i = 1;
        foreach ($statuses as $status) {
            $stmt->bindValue($i++, $status, PDO::PARAM_STR);
        }
        $stmt->bindValue($i++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int) $count->fetchColumn()];
    }

    public function findCourier(int $id): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT id, name, nif, email, phone, status, created_at, validated_at, status_since
               FROM users WHERE id = :id AND role = 'courier'"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** "Approved vehicles" pop-up of All couriers. */
    public function approvedVehiclesOf(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::VEHICLE_COLUMNS . ' ' . self::VEHICLE_JOINS . "
              WHERE v.courier_id = :id AND v.status = 'approved'
              ORDER BY v.is_active DESC, v.license_plate"
        );
        $stmt->execute([':id' => $courierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findCourierDocument(int $docId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT d.id, d.courier_id, d.doc_type, d.doc_number, d.expiry_date, d.doc_file, d.status, d.submitted_at,
                    u.name AS courier_name, u.status AS courier_status
               FROM courier_documents d
               JOIN users u ON u.id = d.courier_id
              WHERE d.id = :id'
        );
        $stmt->execute([':id' => $docId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * One new document of an active courier → approved or rejected. Older
     * new documents of the same kind (e.g. two citizen cards sent before
     * staff looked) are rejected as replaced. The approved one becomes the
     * document in force (the newest approved of its kind).
     *
     * @param string[] $kindTypes doc types of the same kind (citizen_card + passport, or driving_licence)
     * @return bool false when the document was not pending any more
     */
    public function reviewCourierDocument(int $docId, string $status, int $staffId, ?string $note, array $kindTypes): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT id, courier_id, submitted_at FROM courier_documents WHERE id = :id AND status = 'pending' FOR UPDATE"
            );
            $stmt->execute([':id' => $docId]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$doc) {
                $this->db->rollBack();
                return false;
            }
            $this->db->prepare(
                'UPDATE courier_documents SET status = :status, reviewed_at = NOW(), reviewed_by = :staff, review_note = :note
                  WHERE id = :id'
            )->execute([':status' => $status, ':staff' => $staffId, ':note' => $note, ':id' => $docId]);

            if ($kindTypes) {
                $in = implode(', ', array_fill(0, count($kindTypes), '?'));
                $this->db->prepare(
                    "UPDATE courier_documents
                        SET status = 'rejected', reviewed_at = NOW(), reviewed_by = ?, review_note = 'Replaced by a newer document'
                      WHERE courier_id = ? AND status = 'pending' AND id <> ? AND doc_type IN ($in)
                        AND (submitted_at < ? OR (submitted_at = ? AND id < ?))"
                )->execute(array_merge(
                    [$staffId, (int) $doc['courier_id'], $docId],
                    array_values($kindTypes),
                    [$doc['submitted_at'], $doc['submitted_at'], $docId]
                ));
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * New courier validated: the account becomes active and its documents
     * approved, in one transaction.
     * @return bool false when the account was not pending any more
     */
    public function approveCourier(int $id, int $staffId): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE users SET status = 'active', validated_at = NOW(), validated_by = :staff, status_since = NOW()
                  WHERE id = :id AND role = 'courier' AND status = 'pending'"
            );
            $stmt->execute([':staff' => $staffId, ':id' => $id]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            $this->reviewDocuments($id, 'approved', $staffId, null);
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** New courier not accepted: account rejected, documents rejected. */
    public function rejectCourier(int $id, int $staffId): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE users SET status = 'rejected', validated_at = NOW(), validated_by = :staff, status_since = NOW()
                  WHERE id = :id AND role = 'courier' AND status = 'pending'"
            );
            $stmt->execute([':staff' => $staffId, ':id' => $id]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            $this->reviewDocuments($id, 'rejected', $staffId, 'Courier account not approved');
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The pending documents of a courier → approved or rejected.
     * @return int documents changed
     */
    public function reviewDocuments(int $courierId, string $status, int $staffId, ?string $note): int
    {
        $stmt = $this->db->prepare(
            "UPDATE courier_documents
                SET status = :status, reviewed_at = NOW(), reviewed_by = :staff, review_note = :note
              WHERE courier_id = :id AND status = 'pending'"
        );
        $stmt->execute([':status' => $status, ':staff' => $staffId, ':note' => $note, ':id' => $courierId]);
        return $stmt->rowCount();
    }

    /**
     * Deactivate (active → inactive) or reactivate (inactive → active).
     * A deactivated courier also loses the dispatch proposal he has open,
     * so the order goes to the next courier.
     */
    public function changeCourierStatus(int $id, string $from, string $to): bool
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE users SET status = :to, status_since = NOW()
                  WHERE id = :id AND role = 'courier' AND status = :from"
            );
            $stmt->execute([':to' => $to, ':id' => $id, ':from' => $from]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            if ($to === 'inactive') {
                $this->db->prepare(
                    "UPDATE dispatch_proposals SET status = 'expired'
                      WHERE courier_id = :id AND status = 'pending'"
                )->execute([':id' => $id]);
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /* =================== vehicles =================== */

    /**
     * Cards of Vehicle management; "expiring" = an approved vehicle with a
     * document that ends within $days days (today included).
     */
    public function vehicleCounts(int $days): array
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(v.status = 'pending'
                       OR (v.status IN ('approved', 'blocked') AND EXISTS (
                             SELECT 1 FROM vehicle_documents d WHERE d.vehicle_id = v.id AND d.status = 'pending'))), 0) AS pending,
                    COALESCE(SUM(v.status = 'approved'), 0) AS approved,
                    COALESCE(SUM(v.status = 'approved'
                       AND (v.insurance_expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL :d1 DAY
                            OR v.inspection_expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL :d2 DAY)), 0) AS expiring,
                    COALESCE(SUM(v.status = 'blocked'), 0) AS blocked
               FROM vehicles v"
        );
        $stmt->bindValue(':d1', $days, PDO::PARAM_INT);
        $stmt->bindValue(':d2', $days, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
    }

    /**
     * Vehicles waiting for staff: new vehicles, and vehicles in use that
     * sent a new insurance / inspection certificate. Oldest request first.
     */
    public function pendingVehicles(): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::VEHICLE_COLUMNS . ",
                    CASE WHEN v.status = 'pending' THEN v.created_at
                         ELSE (SELECT MIN(d.submitted_at) FROM vehicle_documents d
                                WHERE d.vehicle_id = v.id AND d.status = 'pending')
                    END AS requested_at
               " . self::VEHICLE_JOINS . "
              WHERE v.status = 'pending'
                 OR (v.status IN ('approved', 'blocked') AND EXISTS (
                       SELECT 1 FROM vehicle_documents d WHERE d.vehicle_id = v.id AND d.status = 'pending'))
              ORDER BY requested_at, v.id"
        );
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Certificates of some vehicles, newest first (only pending ones with $onlyPending).
     * @return array<int, array> vehicle id → rows
     */
    public function documentsOfVehicles(array $vehicleIds, bool $onlyPending): array
    {
        $out = array_fill_keys(array_map('intval', $vehicleIds), []);
        if (!$vehicleIds) {
            return $out;
        }
        $in = implode(', ', array_fill(0, count($vehicleIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT id, vehicle_id, doc_type, expiry_date, doc_file, status, submitted_at, reviewed_at, review_note
               FROM vehicle_documents
              WHERE vehicle_id IN ($in)" . ($onlyPending ? " AND status = 'pending'" : '') . '
              ORDER BY submitted_at DESC, id DESC'
        );
        $stmt->execute(array_values(array_map('intval', $vehicleIds)));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['vehicle_id']][] = $row;
        }
        return $out;
    }

    /**
     * "All vehicles": one page, by licence plate.
     * @return array{items: array, total: int}
     */
    public function findVehicles(array $statuses, int $limit, int $offset): array
    {
        $in = implode(', ', array_fill(0, count($statuses), '?'));
        $count = $this->db->prepare("SELECT COUNT(*) FROM vehicles WHERE status IN ($in)");
        $count->execute(array_values($statuses));

        $stmt = $this->db->prepare(
            'SELECT ' . self::VEHICLE_COLUMNS . ' ' . self::VEHICLE_JOINS . "
              WHERE v.status IN ($in)
              ORDER BY v.license_plate, v.id
              LIMIT ? OFFSET ?"
        );
        $i = 1;
        foreach ($statuses as $status) {
            $stmt->bindValue($i++, $status, PDO::PARAM_STR);
        }
        $stmt->bindValue($i++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($i, $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => (int) $count->fetchColumn()];
    }

    public function findVehicle(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::VEHICLE_COLUMNS . ' ' . self::VEHICLE_JOINS . ' WHERE v.id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * New vehicle approved: its certificates are approved (the newest of
     * each type is copied into the vehicle) and the vehicle can be used.
     * @return bool false when it was not pending any more
     */
    public function approveVehicle(int $id, int $staffId): bool
    {
        return $this->inTransaction(function () use ($id, $staffId): bool {
            if (!in_array($this->lockVehicleStatus($id), ['pending'], true)) {
                return false;
            }
            $this->applyPendingDocuments($id, $staffId);
            $this->db->prepare(
                "UPDATE vehicles SET status = 'approved', reviewed_at = NOW(), reviewed_by = :staff, review_note = NULL
                  WHERE id = :id"
            )->execute([':staff' => $staffId, ':id' => $id]);
            return true;
        });
    }

    /**
     * New certificates of a vehicle in use approved: copied into the
     * vehicle; a blocked vehicle with both documents valid again is approved.
     */
    public function approveVehicleDocuments(int $id, int $staffId): bool
    {
        return $this->inTransaction(function () use ($id, $staffId): bool {
            if (!in_array($this->lockVehicleStatus($id), ['approved', 'blocked'], true)
                || $this->applyPendingDocuments($id, $staffId) === 0) {
                return false;
            }
            $this->db->prepare(
                "UPDATE vehicles SET status = 'approved'
                  WHERE id = :id AND status = 'blocked'
                    AND insurance_expiry_date >= CURDATE() AND inspection_expiry_date >= CURDATE()"
            )->execute([':id' => $id]);
            return true;
        });
    }

    /** New vehicle not accepted: vehicle and certificates rejected. */
    public function rejectVehicle(int $id, int $staffId, ?string $note): bool
    {
        return $this->inTransaction(function () use ($id, $staffId, $note): bool {
            if ($this->lockVehicleStatus($id) !== 'pending') {
                return false;
            }
            $this->db->prepare(
                "UPDATE vehicles SET status = 'rejected', is_active = 0, reviewed_at = NOW(),
                                     reviewed_by = :staff, review_note = :note
                  WHERE id = :id"
            )->execute([':staff' => $staffId, ':note' => $note, ':id' => $id]);
            $this->rejectPendingDocuments($id, $staffId, $note);
            return true;
        });
    }

    /** New certificates not accepted: the ones in force stay. @return int certificates rejected */
    public function rejectVehicleDocuments(int $id, int $staffId, ?string $note): int
    {
        return $this->rejectPendingDocuments($id, $staffId, $note);
    }

    /**
     * Staff takes a blocked vehicle out for good (the courier didn't
     * renew the expired document).
     */
    public function disapproveVehicle(int $id, int $staffId, ?string $note): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE vehicles SET status = 'disapproved', is_active = 0, reviewed_at = NOW(),
                                 reviewed_by = :staff, review_note = :note
              WHERE id = :id AND status = 'blocked'"
        );
        $stmt->execute([':staff' => $staffId, ':note' => $note, ':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /* =================== helpers =================== */

    /** Status of the vehicle, with the row locked until the end of the transaction. */
    private function lockVehicleStatus(int $id): ?string
    {
        $stmt = $this->db->prepare('SELECT status FROM vehicles WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $id]);
        $status = $stmt->fetchColumn();
        return $status !== false ? $status : null;
    }

    /**
     * The newest pending certificate of each type is approved and copied
     * into the vehicle; older pending ones of the same type were replaced.
     * @return int certificates approved
     */
    private function applyPendingDocuments(int $vehicleId, int $staffId): int
    {
        $rows = $this->db->prepare(
            "SELECT id, doc_type, expiry_date, doc_file FROM vehicle_documents
              WHERE vehicle_id = :id AND status = 'pending'
              ORDER BY submitted_at DESC, id DESC"
        );
        $rows->execute([':id' => $vehicleId]);

        $review = $this->db->prepare(
            'UPDATE vehicle_documents SET status = :status, reviewed_at = NOW(), reviewed_by = :staff, review_note = :note
              WHERE id = :id'
        );
        $approved = 0;
        $seen = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $doc) {
            $type = $doc['doc_type'];
            if (!in_array($type, self::DOC_TYPES, true)) {
                continue;
            }
            if (isset($seen[$type])) {
                $review->execute([':status' => 'rejected', ':staff' => $staffId,
                                  ':note' => 'Replaced by a newer certificate', ':id' => $doc['id']]);
                continue;
            }
            $seen[$type] = true;
            $review->execute([':status' => 'approved', ':staff' => $staffId, ':note' => null, ':id' => $doc['id']]);
            // column names come from the fixed list DOC_TYPES, never from the request
            $this->db->prepare(
                "UPDATE vehicles SET {$type}_expiry_date = :expiry, {$type}_doc = :file WHERE id = :id"
            )->execute([':expiry' => $doc['expiry_date'], ':file' => $doc['doc_file'], ':id' => $vehicleId]);
            $approved++;
        }
        return $approved;
    }

    private function rejectPendingDocuments(int $vehicleId, int $staffId, ?string $note): int
    {
        $stmt = $this->db->prepare(
            "UPDATE vehicle_documents SET status = 'rejected', reviewed_at = NOW(), reviewed_by = :staff, review_note = :note
              WHERE vehicle_id = :id AND status = 'pending'"
        );
        $stmt->execute([':staff' => $staffId, ':note' => $note, ':id' => $vehicleId]);
        return $stmt->rowCount();
    }

    /** Runs $work in a transaction; rolls back when it returns false or throws. */
    private function inTransaction(callable $work): bool
    {
        $this->db->beginTransaction();
        try {
            if ($work() !== true) {
                $this->db->rollBack();
                return false;
            }
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
