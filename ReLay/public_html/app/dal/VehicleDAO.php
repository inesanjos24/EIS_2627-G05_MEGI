<?php
require_once __DIR__ . '/../core/Database.php';

/**
 * VehicleDAO: vehicles of the courier- DAL, PDO prepared statements only.
 *
 * Tables of 01_schema.sql: vehicle_types (limits), vehicles (the vehicle
 * and the certificates in force) and vehicle_documents (every certificate
 * uploaded; a new one waits for Staff as 'pending').
 */
class VehicleDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** All vehicle types with their limits, smallest first. */
    public function findTypes(): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, limit_weight_kg, limit_vol_m3
               FROM vehicle_types
              ORDER BY limit_weight_kg'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function findType(int $typeId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, name, limit_weight_kg, limit_vol_m3 FROM vehicle_types WHERE id = :id'
        );
        $stmt->execute([':id' => $typeId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Vehicles of one courier, the active one first, with the type and
     * how many certificates are still waiting for Staff.
     */
    public function findByCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            "SELECT v.id, v.license_plate, v.model, v.status, v.is_active,
                    v.max_weight_kg, v.max_vol_m3,
                    v.insurance_expiry_date, v.insurance_doc,
                    v.inspection_expiry_date, v.inspection_doc,
                    v.created_at, v.review_note,
                    t.id AS type_id, t.name AS type_name,
                    t.limit_weight_kg, t.limit_vol_m3,
                    (SELECT COUNT(*) FROM vehicle_documents vd
                      WHERE vd.vehicle_id = v.id AND vd.status = 'pending') AS pending_documents
               FROM vehicles v
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
              WHERE v.courier_id = :courier
              ORDER BY v.is_active DESC, v.created_at"
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll();
    }

    /** One vehicle, only if it belongs to this courier (null otherwise). */
    public function findOwned(int $vehicleId, int $courierId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT v.*, t.name AS type_name, t.limit_weight_kg, t.limit_vol_m3
               FROM vehicles v
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
              WHERE v.id = :id AND v.courier_id = :courier'
        );
        $stmt->execute([':id' => $vehicleId, ':courier' => $courierId]);
        return $stmt->fetch() ?: null;
    }

    /** The vehicle the courier is using now (null if none). */
    public function findActive(int $courierId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT v.*, t.name AS type_name, t.limit_weight_kg, t.limit_vol_m3
               FROM vehicles v
               JOIN vehicle_types t ON t.id = v.vehicle_type_id
              WHERE v.courier_id = :courier AND v.is_active = 1'
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetch() ?: null;
    }

    public function plateExists(string $plate): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicles WHERE license_plate = :plate');
        $stmt->execute([':plate' => $plate]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * New vehicle ('pending') and its two certificates, in ONE transaction:
     * either the three rows are saved, or none is.
     * @param array $v    courier_id, vehicle_type_id, license_plate, model, max_weight_kg,
     *                    max_vol_m3, insurance_expiry_date, inspection_expiry_date
     * @param array $docs ['insurance' => file, 'inspection' => file]
     * @return int id of the new vehicle
     */
    public function createWithDocuments(array $v, array $docs): int
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO vehicles (courier_id, vehicle_type_id, status, license_plate, model,
                                       max_weight_kg, max_vol_m3,
                                       insurance_expiry_date, inspection_expiry_date, is_active)
                 VALUES (:courier, :type, 'pending', :plate, :model, :kg, :m3, :insurance, :inspection, 0)"
            );
            $stmt->execute([
                ':courier'    => $v['courier_id'],
                ':type'       => $v['vehicle_type_id'],
                ':plate'      => $v['license_plate'],
                ':model'      => $v['model'],
                ':kg'         => $v['max_weight_kg'],
                ':m3'         => $v['max_vol_m3'],
                ':insurance'  => $v['insurance_expiry_date'],
                ':inspection' => $v['inspection_expiry_date'],
            ]);
            $vehicleId = (int) $this->db->lastInsertId();

            $this->insertDocument($vehicleId, 'insurance', $v['insurance_expiry_date'], $docs['insurance']);
            $this->insertDocument($vehicleId, 'inspection', $v['inspection_expiry_date'], $docs['inspection']);

            $this->db->commit();
            return $vehicleId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** A renewed certificate, waiting for Staff ('pending'). @return int its id */
    public function insertDocument(int $vehicleId, string $docType, string $expiryDate, string $file): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO vehicle_documents (vehicle_id, doc_type, expiry_date, doc_file, status)
             VALUES (:vehicle, :type, :expiry, :file, 'pending')"
        );
        $stmt->execute([
            ':vehicle' => $vehicleId,
            ':type'    => $docType,
            ':expiry'  => $expiryDate,
            ':file'    => $file,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Makes this the courier's active vehicle, in one transaction:
     * all his vehicles off, then this one on.
     */
    public function setActive(int $courierId, int $vehicleId): void
    {
        $this->db->beginTransaction();
        try {
            $off = $this->db->prepare('UPDATE vehicles SET is_active = 0 WHERE courier_id = :courier');
            $off->execute([':courier' => $courierId]);

            $on = $this->db->prepare(
                'UPDATE vehicles SET is_active = 1 WHERE id = :id AND courier_id = :courier'
            );
            $on->execute([':id' => $vehicleId, ':courier' => $courierId]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}