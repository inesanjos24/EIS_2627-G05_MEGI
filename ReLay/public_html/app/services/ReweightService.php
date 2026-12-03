<?php
require_once __DIR__ . '/PricingService.php';

/**
 * ReweightService — WP4 Re-weighting → Return to Origin (RTO).
 *
 * While an order is Initiated or In Progress, the courier weighs the
 * parcel. If the real weight is higher than the declared one:
 *   1. the price is recalculated with PricingService, with the rates
 *      stored in the order (the ones the client paid with);
 *   2. the client owes the difference in price PLUS the distance
 *      origin → destination (the trip back), at the order's rate per km;
 *   3. the order goes to `rto_hold` and the courier must stop.
 * After the client pays, release() lets the order continue or return.
 *
 * In 01_schema.sql the result is kept in the order itself
 * (actual_weight_kg, reweighed_at, rto_reason, rto_amount_due,
 * rto_outcome 'deliver' | 'return') and the charge in payments
 * (type 'rto_fee').
 *
 * This file holds the rules that need no database (assess()). The
 * parts that save to the database — submit() and release() — come
 * with ReweightDAO.
 */
class ReweightService
{
    /** Order statuses in which the courier can re-weigh (spec, WP4). */
    public const ALLOWED_STATUSES = ['initiated', 'in_progress'];

    /** Same upper limit as the heaviest vehicle type (truck). */
    public const MAX_WEIGHT_KG = 3500;

    public static function canReweigh(string $status): bool
    {
        return in_array(strtolower($status), self::ALLOWED_STATUSES, true);
    }

    /**
     * Checks the weight typed by the courier.
     * @return string|null error message, or null when valid
     */
    public static function validateActualWeight($input): ?string
    {
        $kg = PricingService::toNumber($input);
        if ($kg === null) {
            return 'Measured weight is required and must be a number.';
        }
        if ($kg <= 0) {
            return 'Measured weight must be greater than 0.';
        }
        if ($kg > self::MAX_WEIGHT_KG) {
            return 'Measured weight must be between 0 and ' . self::MAX_WEIGHT_KG . ' kg.';
        }
        return null;
    }

    /**
     * Decides what happens to an order after it is weighed.
     *
     * @param array $order row of orders: status, declared_weight_kg, volume_m3, distance_km
     *                     and, when present, fee_base, rate_km, rate_kg, price_total
     * @param float $actualKg weight measured by the courier
     * @param Settings|null $rates null = the order's own rates (or the current ones)
     * @return array{rto: bool, declared_weight_kg: float, actual_weight_kg: float, difference_kg: float,
     *               original_price: float, new_price: float, price_difference: float,
     *               return_distance_km: float, return_fee: float, amount_due: float, reason: string}
     * @throws DomainException when the order is not Initiated / In Progress
     * @throws InvalidArgumentException when a value is invalid
     */
    public static function assess(array $order, float $actualKg, ?Settings $rates = null): array
    {
        $status = (string) ($order['status'] ?? '');
        if (!self::canReweigh($status)) {
            throw new DomainException('The weight can only be checked while the order is Initiated or In Progress.');
        }
        $error = self::validateActualWeight($actualKg);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }

        $declared = (float) $order['declared_weight_kg'];
        $m3 = (float) ($order['volume_m3'] ?? 0);
        $km = (float) ($order['distance_km'] ?? 0);
        $rates = $rates ?? self::orderRates($order) ?? PricingService::currentRates();

        $base = [
            'declared_weight_kg' => round($declared, 3),
            'actual_weight_kg'   => round($actualKg, 3),
            'difference_kg'      => round(max(0, $actualKg - $declared), 3),
        ];

        // Lighter or equal: nothing changes, the delivery goes on.
        if ($actualKg <= $declared) {
            return $base + [
                'rto'                => false,
                'original_price'     => 0.0,
                'new_price'          => 0.0,
                'price_difference'   => 0.0,
                'return_distance_km' => 0.0,
                'return_fee'         => 0.0,
                'amount_due'         => 0.0,
                'reason'             => 'Weight confirmed.',
            ];
        }

        // Heavier: same distance and volume, new weight → new price
        $before = PricingService::quote($km, $declared, $m3, $rates);
        $after = PricingService::quote($km, $actualKg, $m3, $rates);
        // the price the client really paid, when the order has it
        $originalPrice = isset($order['price_total']) ? round((float) $order['price_total'], 2) : $before['total'];
        $priceDifference = max(0, $after['total'] - $originalPrice);
        $returnFee = $km * $rates->rateKm;

        return $base + [
            'rto'                => true,
            'original_price'     => $originalPrice,
            'new_price'          => $after['total'],
            'price_difference'   => round($priceDifference, 2),
            'return_distance_km' => round($km, 2),
            'return_fee'         => round($returnFee, 2),
            'amount_due'         => round($priceDifference + $returnFee, 2),
            'reason'             => sprintf(
                'Measured weight %s kg is higher than the declared %s kg.',
                self::kg($actualKg),
                self::kg($declared)
            ),
        ];
    }

    /** The rates copied into the order when it was created (01_schema.sql). */
    private static function orderRates(array $order): ?Settings
    {
        foreach (['fee_base', 'rate_km', 'rate_kg'] as $key) {
            if (!isset($order[$key]) || (float) $order[$key] <= 0) {
                return null;
            }
        }
        return new Settings((float) $order['fee_base'], (float) $order['rate_km'], (float) $order['rate_kg']);
    }

    private static function kg(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
