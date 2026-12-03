<?php
/**
 * Settings — the pricing rates the administrator can change
 * (Sprint 2, section 5). One row in the `settings` table.
 *
 *   fee_base  fixed fee per order (€)
 *   rate_km   price per km of road distance (€/km)
 *   rate_kg   price per kg of chargeable weight (€/kg)
 *
 * Plain entity: no SQL here (that is SettingsDAO, in the DAL) and
 * no business rules (that is PricingService, in the BLL).
 */
class Settings
{
    /** Values from the spec, used until the table has a row. */
    public const DEFAULT_FEE_BASE = 2.50;
    public const DEFAULT_RATE_KM  = 0.40;
    public const DEFAULT_RATE_KG  = 0.30;

    public float $feeBase;
    public float $rateKm;
    public float $rateKg;
    public ?string $updatedAt;   // ISO 8601, e.g. 2026-11-27T15:30:00
    public ?int $updatedBy;      // id of the admin who changed them
    public ?string $updatedByName; // users.name of that admin ("Last changed by")

    public function __construct(
        float $feeBase = self::DEFAULT_FEE_BASE,
        float $rateKm = self::DEFAULT_RATE_KM,
        float $rateKg = self::DEFAULT_RATE_KG,
        ?string $updatedAt = null,
        ?int $updatedBy = null,
        ?string $updatedByName = null
    ) {
        $this->feeBase = $feeBase;
        $this->rateKm = $rateKm;
        $this->rateKg = $rateKg;
        $this->updatedAt = $updatedAt;
        $this->updatedBy = $updatedBy;
        $this->updatedByName = $updatedByName;
    }

    /** The spec's default rates (€2.50, €0.40/km, €0.30/kg). */
    public static function defaults(): self
    {
        return new self();
    }

    /** Builds the entity from a database row (snake_case columns). */
    public static function fromRow(array $row): self
    {
        return new self(
            (float) $row['fee_base'],
            (float) $row['rate_km'],
            (float) $row['rate_kg'],
            $row['updated_at'] ?? null,
            isset($row['updated_by']) ? (int) $row['updated_by'] : null,
            $row['updated_by_name'] ?? null
        );
    }

    /** Shape sent to the browser in {"data": …}. */
    public function toArray(): array
    {
        return [
            'fee_base'   => $this->feeBase,
            'rate_km'    => $this->rateKm,
            'rate_kg'    => $this->rateKg,
            'updated_at' => $this->updatedAt,
            'updated_by' => $this->updatedBy,
            'updated_by_name' => $this->updatedByName,
        ];
    }
}
