<?php
require_once __DIR__ . '/PricingService.php';

/** The user may not do this to this order (HTTP 403). */
class ReweightForbiddenException extends RuntimeException
{
}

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
 * After the client pays, release() lets the order go on: delivered
 * ('deliver') or taken back to the origin ('return').
 *
 * In 01_schema.sql the result is kept in the order itself
 * (actual_weight_kg, reweighed_at, rto_reason, rto_amount_due,
 * rto_outcome) and the charge in payments (type 'rto_fee').
 * The SQL is in ReweightDAO.
 *
 * Exceptions → HTTP: InvalidArgumentException / DomainException 422,
 * OutOfBoundsException 404, ReweightForbiddenException 403.
 */
class ReweightService
{
    /** Order statuses in which the courier can re-weigh (spec, WP4). */
    public const ALLOWED_STATUSES = ['initiated', 'in_progress'];

    /** What the client can choose after paying. */
    public const OUTCOMES = ['deliver', 'return'];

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
     * Decides what happens to an order after it is weighed (no database).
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
        if (!self::canReweigh((string) ($order['status'] ?? ''))) {
            throw new DomainException('The weight can only be checked while the order is Initiated or In Progress.');
        }
        $error = self::validateActualWeight($actualKg);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        return self::calculate($order, $actualKg, $rates);
    }

    /**
     * Courier: saves the measured weight of an order.
     * Heavier → order in rto_hold, rto_fee payment pending, client alerted.
     *
     * @param array $courier Auth::user() of the courier (id, role)
     * @return array state() of the order after the change
     */
    public static function submit(int $orderId, $actualKg, array $courier, ?ReweightDAO $dao = null): array
    {
        $dao = $dao ?? self::dao();

        $error = self::validateActualWeight($actualKg);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        $kg = PricingService::toNumber($actualKg);

        $order = self::order($dao, $orderId);
        if (($courier['role'] ?? '') !== 'courier' || (int) $order['courier_id'] !== (int) ($courier['id'] ?? 0)) {
            throw new ReweightForbiddenException('Only the courier assigned to this order can weigh it.');
        }
        if ($order['reweighed_at'] !== null) {
            throw new DomainException('This parcel was already weighed.');
        }

        $result = self::assess($order, $kg);
        $saved = $result['rto']
            ? $dao->saveRto($orderId, (int) $order['client_id'], $kg, $result['reason'], $result['amount_due']) !== null
            : $dao->saveConfirmed($orderId, $kg);
        if (!$saved) {
            throw new DomainException('The order changed in the meantime. Reload the page and try again.');
        }
        return self::state($orderId, $courier, $dao);
    }

    /**
     * After the rto_fee payment succeeded: the order leaves rto_hold.
     * Called by the client (or an admin) with their choice, or by
     * PaymentService when the payment is confirmed ($user = null).
     *
     * @param string $outcome 'deliver' (go on to the destination) or 'return' (back to the origin)
     */
    public static function release(int $orderId, string $outcome = 'deliver', ?array $user = null,
                                   ?ReweightDAO $dao = null): array
    {
        $dao = $dao ?? self::dao();
        if (!in_array($outcome, self::OUTCOMES, true)) {
            throw new InvalidArgumentException('Choose deliver or return.');
        }
        $order = self::order($dao, $orderId);
        if ($user !== null) {
            $role = $user['role'] ?? '';
            $owner = $role === 'client' && (int) $order['client_id'] === (int) ($user['id'] ?? 0);
            if (!$owner && $role !== 'admin') {
                throw new ReweightForbiddenException('Only the client of this order can choose what happens to it.');
            }
        }
        if ($order['status'] !== 'rto_hold') {
            throw new DomainException('This order is not on hold.');
        }
        $payment = $dao->findRtoPayment($orderId);
        if ($payment === null || $payment['status'] !== 'succeeded') {
            throw new DomainException('The extra amount has not been paid yet.');
        }
        if (!$dao->release($orderId, $outcome)) {
            throw new DomainException('The order changed in the meantime. Reload the page and try again.');
        }
        return self::state($orderId, $user, $dao);
    }

    /**
     * What the courier / client / staff see about the weight check of
     * one order. $user null = internal call (no access check).
     */
    public static function state(int $orderId, ?array $user = null, ?ReweightDAO $dao = null): array
    {
        $dao = $dao ?? self::dao();
        $order = self::order($dao, $orderId);

        if ($user !== null) {
            $role = $user['role'] ?? '';
            $id = (int) ($user['id'] ?? 0);
            $allowed = in_array($role, ['admin', 'staff'], true)
                || ($role === 'client' && (int) $order['client_id'] === $id)
                || ($role === 'courier' && (int) $order['courier_id'] === $id);
            if (!$allowed) {
                throw new ReweightForbiddenException('You can only see your own orders.');
            }
        }

        $checked = $order['actual_weight_kg'] !== null;
        $payment = $dao->findRtoPayment($orderId);
        return [
            'order_id'           => (int) $order['id'],
            'status'             => $order['status'],
            'can_reweigh'        => !$checked && self::canReweigh($order['status']),
            'declared_weight_kg' => (float) $order['declared_weight_kg'],
            'actual_weight_kg'   => $checked ? (float) $order['actual_weight_kg'] : null,
            'reweighed_at'       => $order['reweighed_at'] !== null ? str_replace(' ', 'T', $order['reweighed_at']) : null,
            'rto'                => $order['rto_amount_due'] !== null,
            'rto_reason'         => $order['rto_reason'],
            'amount_due'         => $order['rto_amount_due'] !== null ? (float) $order['rto_amount_due'] : null,
            'rto_outcome'        => $order['rto_outcome'],
            // price lines, recalculated from the order (same rates, same result)
            'breakdown'          => $checked ? self::calculate($order, (float) $order['actual_weight_kg']) : null,
            'payment'            => $payment === null ? null : [
                'id'          => (int) $payment['id'],
                'status'      => $payment['status'],
                'amount'      => (float) $payment['amount'],
                'payment_url' => $payment['payment_url'],
            ],
        ];
    }

    /** The maths of assess(), without the status check. */
    private static function calculate(array $order, float $actualKg, ?Settings $rates = null): array
    {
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
            'rate_km'            => $rates->rateKm,
            'return_fee'         => round($returnFee, 2),
            'amount_due'         => round($priceDifference + $returnFee, 2),
            'reason'             => sprintf(
                'Measured weight %s kg is higher than the declared %s kg.',
                self::kg($actualKg),
                self::kg($declared)
            ),
        ];
    }

    private static function order(ReweightDAO $dao, int $orderId): array
    {
        $order = $dao->findOrder($orderId);
        if ($order === null) {
            throw new OutOfBoundsException('Order not found.');
        }
        return $order;
    }

    private static function dao(): ReweightDAO
    {
        require_once __DIR__ . '/../dal/ReweightDAO.php';
        return new ReweightDAO();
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
