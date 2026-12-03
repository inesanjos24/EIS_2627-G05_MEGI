<?php
require_once __DIR__ . '/../models/Settings.php';

/**
 * PricingService — the order pricing rule (Sprint 2, section 5).
 *
 *   Price = Fee_base + (Distance_km × Rate_km) + (Chargeable_kg × Rate_kg)
 *   Chargeable_kg = MAX(actual weight, volume m³ × 200)
 *
 * It is the only place where a price is calculated: quotes and new
 * orders (Beatriz) and the re-weighting of WP4 (ReweightService)
 * all call quote(), so a change of rates in the admin panel reaches
 * every price.
 *
 * Example from the spec: 15 km, 3 kg, 0.02 m³ with the default rates
 *   → 2.50 + 6.00 + MAX(3, 4) × 0.30 = €9.70
 */
class PricingService
{
    /** kg per m³: 0.02 m³ → 4 kg (same as L×W×H cm / 5000). */
    public const VOLUMETRIC_FACTOR = 200;

    /** Upper limits for the rates, so a typo can't make an order cost thousands. */
    public const MAX_FEE_BASE = 1000;
    public const MAX_RATE_KM = 100;
    public const MAX_RATE_KG = 100;

    /**
     * Price of an order.
     *
     * @param float         $km    road distance origin → destination (GeoService::roadKm)
     * @param float         $kg    total actual weight of the products
     * @param float         $m3    total volume of the products
     * @param Settings|null $rates rates to use; null = the current rates
     * @return array{fee_base: float, distance_km: float, rate_km: float, distance_cost: float,
     *               actual_weight_kg: float, volumetric_weight_kg: float, chargeable_weight_kg: float,
     *               rate_kg: float, weight_cost: float, total: float}
     * @throws InvalidArgumentException when a value is negative or not a number
     */
    public static function quote(float $km, float $kg, float $m3, ?Settings $rates = null): array
    {
        foreach (['Distance' => $km, 'Weight' => $kg, 'Volume' => $m3] as $name => $value) {
            if (!is_finite($value) || $value < 0) {
                throw new InvalidArgumentException("$name must be a number greater than or equal to 0.");
            }
        }

        $rates = $rates ?? self::currentRates();

        $volumetric = $m3 * self::VOLUMETRIC_FACTOR;
        $chargeable = max($kg, $volumetric);
        $distanceCost = $km * $rates->rateKm;
        $weightCost = $chargeable * $rates->rateKg;

        return [
            'fee_base'             => self::money($rates->feeBase),
            'distance_km'          => round($km, 2),
            'rate_km'              => $rates->rateKm,
            'distance_cost'        => self::money($distanceCost),
            'actual_weight_kg'     => round($kg, 3),
            'volumetric_weight_kg' => round($volumetric, 3),
            'chargeable_weight_kg' => round($chargeable, 3),
            'rate_kg'              => $rates->rateKg,
            'weight_cost'          => self::money($weightCost),
            // total from the unrounded parts, then rounded once
            'total'                => self::money($rates->feeBase + $distanceCost + $weightCost),
        ];
    }

    /**
     * Checks the rates sent by the admin panel (PUT api/settings.php).
     * Every rate is required, must be a number and greater than 0.
     *
     * @param array $input e.g. ['fee_base' => '2.50', 'rate_km' => '0,40', 'rate_kg' => 0.3]
     * @return array field => message; empty when everything is valid
     */
    public static function validateRates(array $input): array
    {
        $limits = [
            'fee_base' => ['Base fee', self::MAX_FEE_BASE],
            'rate_km'  => ['Rate per km', self::MAX_RATE_KM],
            'rate_kg'  => ['Rate per kg', self::MAX_RATE_KG],
        ];
        $errors = [];
        foreach ($limits as $field => [$label, $max]) {
            $value = self::toNumber($input[$field] ?? null);
            if ($value === null) {
                $errors[$field] = "$label is required and must be a number.";
            } elseif ($value <= 0) {
                $errors[$field] = "$label must be greater than 0.";
            } elseif ($value > $max) {
                $errors[$field] = "$label can't be more than $max.";
            }
        }
        return $errors;
    }

    /**
     * Builds a Settings object from valid input (call validateRates first).
     */
    public static function ratesFromInput(array $input, ?int $adminId = null, ?string $adminName = null): Settings
    {
        return new Settings(
            round(self::toNumber($input['fee_base']), 2),
            round(self::toNumber($input['rate_km']), 2),
            round(self::toNumber($input['rate_kg']), 2),
            date('c'),
            $adminId,
            $adminName
        );
    }

    /**
     * Saves new rates (PUT api/settings.php) and writes the change in
     * the admin's activity. New orders use them from this moment on;
     * prices already stored in orders don't change.
     *
     * @return array{errors: array, settings: ?Settings}
     */
    public static function updateRates(array $input, ?int $adminId = null, ?string $adminName = null): array
    {
        $errors = self::validateRates($input);
        if ($errors) {
            return ['errors' => $errors, 'settings' => null];
        }
        require_once __DIR__ . '/../dal/SettingsDAO.php';
        $rates = self::ratesFromInput($input, $adminId, $adminName);
        $saved = (new SettingsDAO())->save($rates);
        return ['errors' => [], 'settings' => $saved];
    }

    /**
     * The rates in force. Reads the `settings` table through SettingsDAO;
     * falls back to the spec's defaults while the table has no row
     * (or the DAL isn't installed yet).
     */
    public static function currentRates(): Settings
    {
        $daoFile = __DIR__ . '/../dal/SettingsDAO.php';
        if (is_file($daoFile)) {
            require_once $daoFile;
            $current = (new SettingsDAO())->find();
            if ($current !== null) {
                return $current;
            }
        }
        return Settings::defaults();
    }

    /** "2,50", " 2.5 ", 2.5 → 2.5; empty / text → null */
    public static function toNumber($value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $clean = str_replace(',', '.', trim($value));
        return is_numeric($clean) ? (float) $clean : null;
    }

    private static function money(float $value): float
    {
        return round($value, 2);
    }
}
