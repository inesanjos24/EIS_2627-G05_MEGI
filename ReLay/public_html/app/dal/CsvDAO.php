<?php
require_once __DIR__ . '/AdminDAO.php';

/**
 * CsvDAO — reads and writes for the Import / Export CSV pop-up of the
 * Operational dashboard (tables of 01_schema.sql) — DAL, PDO prepared
 * statements only. The checks of each row are in CsvService.
 */
class CsvDAO extends AdminDAO
{
    /* ---------------- export ---------------- */

    /**
     * Rows of one entity created between $from and $to (both optional,
     * 'Y-m-d H:i:s', $to excluded). Passwords are never read.
     */
    public function export(string $entity, ?string $from, ?string $to): array
    {
        $roles = ['users' => 'client', 'staff' => 'staff', 'couriers' => 'courier'];
        $where = [];
        $params = [];
        $alias = isset($roles[$entity]) ? 'u' : ($entity === 'vehicles' ? 'v' : 'o');
        if ($from !== null) { $where[] = "$alias.created_at >= :from"; $params[':from'] = $from; }
        if ($to !== null)   { $where[] = "$alias.created_at < :to";    $params[':to'] = $to; }

        if (isset($roles[$entity])) {
            $where[] = 'u.role = :role';
            $params[':role'] = $roles[$entity];
            $sql = 'SELECT u.name, u.email, u.phone, u.nif, '
                 . ($entity === 'couriers' ? 'u.driver_license, ' : '')
                 . 'u.status, u.created_at FROM users u';
        } elseif ($entity === 'vehicles') {
            $sql = 'SELECT v.license_plate AS plate, t.name AS vehicle_type, v.model, v.max_weight_kg, v.max_vol_m3,
                           u.email AS courier_email, v.status, v.insurance_expiry_date AS insurance_expiry,
                           v.inspection_expiry_date AS inspection_expiry, v.created_at
                      FROM vehicles v
                      JOIN vehicle_types t ON t.id = v.vehicle_type_id
                      JOIN users u ON u.id = v.courier_id';
        } else {
            $sql = 'SELECT o.id, u.email AS client_email, o.status, o.origin_lat, o.origin_lng,
                           o.dest_lat AS destination_lat, o.dest_lng AS destination_lng, o.distance_km,
                           o.declared_weight_kg AS weight_kg, o.volume_m3, o.price_total AS price_eur,
                           o.paid_at, o.created_at
                      FROM orders o JOIN users u ON u.id = o.client_id';
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY $alias.created_at, $alias.id";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ---------------- lookups for the checks ---------------- */

    /** Which of these values already exist in users.$column (email, nif, username). */
    public function existingUserValues(string $column, array $values): array
    {
        if (!in_array($column, ['email', 'nif', 'username'], true) || !$values) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($values), '?'));
        $stmt = $this->db->prepare("SELECT LOWER($column) FROM users WHERE LOWER($column) IN ($in)");
        $stmt->execute(array_values(array_map('strtolower', $values)));
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** Existing license plates (upper case) among these. */
    public function existingPlates(array $plates): array
    {
        if (!$plates) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($plates), '?'));
        $stmt = $this->db->prepare("SELECT UPPER(license_plate) FROM vehicles WHERE UPPER(license_plate) IN ($in)");
        $stmt->execute(array_values(array_map('strtoupper', $plates)));
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** email (lower case) => id of the active users with this role, among these emails. */
    public function userIdsByEmail(string $role, array $emails): array
    {
        if (!$emails) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($emails), '?'));
        $stmt = $this->db->prepare(
            "SELECT LOWER(email), id FROM users WHERE role = ? AND status = 'active' AND LOWER(email) IN ($in)"
        );
        $stmt->execute(array_merge([$role], array_map('strtolower', array_values($emails))));
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** name (lower case) => [id, name, limit_weight_kg, limit_vol_m3] */
    public function vehicleTypes(): array
    {
        $stmt = $this->db->prepare('SELECT id, name, limit_weight_kg, limit_vol_m3 FROM vehicle_types');
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $out[strtolower($t['name'])] = [
                'id' => (int) $t['id'], 'name' => $t['name'],
                'kg' => (float) $t['limit_weight_kg'], 'm3' => (float) $t['limit_vol_m3'],
            ];
        }
        return $out;
    }

    /* ---------------- import: all rows in one transaction ---------------- */

    /**
     * Inserts the valid rows and logs the import, all or nothing.
     * @param callable $insertRow function (CsvDAO $dao, array $row): void
     */
    public function importAll(array $rows, callable $insertRow, ?int $adminId, string $details): void
    {
        $this->db->beginTransaction();
        try {
            foreach ($rows as $row) {
                $insertRow($this, $row);
            }
            $this->logActivity($adminId, 'csv_imported', null, null, $details);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function insertUser(array $u): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (role, status, name, username, email, phone, nif, password_hash,
                                driver_license, validated_at, validated_by, status_since)
             VALUES (:role, :status, :name, :username, :email, :phone, :nif, :hash,
                     :license, :validated_at, :validated_by, NOW())'
        );
        $stmt->execute([
            ':role' => $u['role'], ':status' => $u['status'], ':name' => $u['name'], ':username' => $u['username'],
            ':email' => $u['email'], ':phone' => $u['phone'], ':nif' => $u['nif'], ':hash' => $u['password_hash'],
            ':license' => $u['driver_license'], ':validated_at' => $u['validated_at'], ':validated_by' => $u['validated_by'],
        ]);
    }

    public function insertVehicle(array $v): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO vehicles (courier_id, vehicle_type_id, status, license_plate, model, max_weight_kg,
                                   max_vol_m3, insurance_expiry_date, inspection_expiry_date)
             VALUES (:courier, :type, 'pending', :plate, :model, :kg, :m3, :insurance, :inspection)"
        );
        $stmt->execute([
            ':courier' => $v['courier_id'], ':type' => $v['vehicle_type_id'], ':plate' => $v['plate'],
            ':model' => $v['model'], ':kg' => $v['max_weight_kg'], ':m3' => $v['max_vol_m3'],
            ':insurance' => $v['insurance_expiry'], ':inspection' => $v['inspection_expiry'],
        ]);
    }

    public function insertOrder(array $o): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO orders (client_id, status, origin_lat, origin_lng, dest_lat, dest_lng, distance_km,
                                 declared_weight_kg, volume_m3, chargeable_weight_kg, fee_base, rate_km, rate_kg,
                                 price_total)
             VALUES (:client, 'pending', :olat, :olng, :dlat, :dlng, :km, :kg, :m3, :charged,
                     :fee_base, :rate_km, :rate_kg, :price)"
        );
        $stmt->execute([
            ':client' => $o['client_id'], ':olat' => $o['origin_lat'], ':olng' => $o['origin_lng'],
            ':dlat' => $o['destination_lat'], ':dlng' => $o['destination_lng'], ':km' => $o['distance_km'],
            ':kg' => $o['weight_kg'], ':m3' => $o['volume_m3'], ':charged' => $o['chargeable_weight_kg'],
            ':fee_base' => $o['fee_base'], ':rate_km' => $o['rate_km'], ':rate_kg' => $o['rate_kg'],
            ':price' => $o['price_total'],
        ]);
    }

    /** Logs an export (no transaction needed). */
    public function logExport(?int $adminId, string $details): void
    {
        $this->logActivity($adminId, 'csv_exported', null, null, $details);
    }
}
