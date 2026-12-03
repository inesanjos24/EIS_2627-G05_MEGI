<?php
require_once __DIR__ . '/../models/Settings.php';

/**
 * SettingsDAO — reads and writes the pricing rates (table `settings`
 * of 01_schema.sql, one row with id = 1; the admin's name comes from users) — DAL, PDO prepared statements only.
 *
 * Saving the rates also writes a `pricing_updated` line in
 * `admin_activity`, in the same transaction: the rates never change
 * without the history knowing who changed them.
 */
class SettingsDAO
{
    private PDO $db;

    /** @param PDO|null $db the shared connection; null = the one from core/Database.php */
    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? self::connection();
    }

    /** The rates in force, or null while the table has no row. */
    public function find(): ?Settings
    {
        $stmt = $this->db->prepare(
            'SELECT s.fee_base, s.rate_km, s.rate_kg, s.updated_at, s.updated_by,
                    u.name AS updated_by_name
               FROM settings s
               LEFT JOIN users u ON u.id = s.updated_by
              WHERE s.id = 1'
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        // ISO 8601 for the browser: "2026-11-15 10:24:00" -> "2026-11-15T10:24:00"
        $row['updated_at'] = $row['updated_at'] !== null ? str_replace(' ', 'T', $row['updated_at']) : null;
        return Settings::fromRow($row);
    }

    /**
     * Stores the rates (insert the first time, update after) and logs
     * the change. Returns the rates as they are now in the table.
     */
    public function save(Settings $rates): Settings
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO settings (id, fee_base, rate_km, rate_kg, updated_at, updated_by)
                 VALUES (1, :fee_base, :rate_km, :rate_kg, NOW(), :updated_by)
                 ON DUPLICATE KEY UPDATE fee_base = VALUES(fee_base), rate_km = VALUES(rate_km),
                   rate_kg = VALUES(rate_kg), updated_at = NOW(), updated_by = VALUES(updated_by)'
            );
            $stmt->execute([
                ':fee_base'        => $rates->feeBase,
                ':rate_km'         => $rates->rateKm,
                ':rate_kg'         => $rates->rateKg,
                ':updated_by'      => $rates->updatedBy,
            ]);

            $log = $this->db->prepare(
                "INSERT INTO admin_activity (admin_id, action, details)
                 VALUES (:admin_id, 'pricing_updated', :details)"
            );
            $log->execute([
                ':admin_id' => $rates->updatedBy,
                ':details'  => sprintf('%.2f € base • %.2f €/km • %.2f €/kg',
                                       $rates->feeBase, $rates->rateKm, $rates->rateKg),
            ]);

            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $this->find();
    }

    /**
     * The only place that knows how core/Database.php (Inês) hands out
     * the PDO connection. If the method has another name, change it here.
     */
    private static function connection(): PDO
    {
        require_once __DIR__ . '/../core/Database.php';
        foreach (['getConnection', 'connect', 'get', 'pdo'] as $method) {
            if (method_exists('Database', $method)) {
                return Database::$method();
            }
        }
        throw new RuntimeException('Database: no method returns the PDO connection.');
    }
}
