<?php
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../models/Payment.php';
require_once __DIR__ . '/../dal/PaymentDAO.php';
require_once __DIR__ . '/MockGatewayClient.php';
require_once __DIR__ . '/PricingService.php';

/** The user may not see or pay this order (HTTP 403). */
class PaymentForbiddenException extends RuntimeException
{
}

/**
 * PaymentService — WP1, virtual payment with MockGateway.
 *
 *   1. quote()   what the "Confirm and pay" pop-up shows (price of the order,
 *                with the rates copied into it from settings when it was created);
 *   2. start()   creates the payment (pending), calls init and gives the
 *                browser the MockGateway URL;
 *   3. confirm() back from MockGateway, asks verify ON THE SERVER. Only a
 *                verified 'succeeded' fills orders.paid_at; the order stays
 *                'pending' and from then on the dispatch (WP3) can offer it
 *                to couriers. Nothing the browser sends can mark it paid.
 *
 * 'rto_fee' (WP4): the payment is created by ReweightDAO::saveRto();
 * here it gets its URL and, once paid, ReweightService::release()
 * lets the order go on.
 *
 * Exceptions → HTTP: InvalidArgumentException / DomainException 422,
 * OutOfBoundsException 404, PaymentForbiddenException 403, GatewayException 502.
 */
class PaymentService
{
    /** Session key with the payment the client is paying now (fallback of payment-return.php). */
    public const SESSION_KEY = 'wp1_payment_id';

    private PaymentDAO $dao;
    private ?MockGatewayClient $gateway;

    public function __construct(?PaymentDAO $dao = null, ?MockGatewayClient $gateway = null)
    {
        $this->dao = $dao ?? new PaymentDAO();
        $this->gateway = $gateway;
    }

    /**
     * Price lines of the pop-up. For 'order' they are rebuilt from the
     * values stored in the order (the same ones used for price_total).
     */
    public function quote(int $orderId, string $type, array $user): array
    {
        $type = self::type($type);
        $order = $this->ownOrder($orderId, $user);
        $this->checkPayable($order, $type);

        $km = (float) $order['distance_km'];
        $kg = (float) $order['chargeable_weight_kg'];
        $amount = $type === 'order' ? (float) $order['price_total'] : (float) $order['rto_amount_due'];

        return [
            'order_id'   => (int) $order['id'],
            'type'       => $type,
            'status'     => $order['status'],
            'origin'     => self::place($order['origin_name'], $order['origin_lat'], $order['origin_lng']),
            'dest'       => self::place($order['dest_name'], $order['dest_lat'], $order['dest_lng']),
            'items'      => (int) $order['items'],
            'weight_kg'  => round((float) $order['declared_weight_kg'], 3),
            'volume_m3'  => round((float) $order['volume_m3'], 4),
            'distance_km'=> round($km, 2),
            'breakdown'  => $type === 'order' ? [
                'fee_base'             => round((float) $order['fee_base'], 2),
                'rate_km'              => round((float) $order['rate_km'], 2),
                'distance_cost'        => round($km * (float) $order['rate_km'], 2),
                'chargeable_weight_kg' => round($kg, 3),
                'rate_kg'              => round((float) $order['rate_kg'], 2),
                'weight_cost'          => round($kg * (float) $order['rate_kg'], 2),
            ] : $this->rtoBreakdown($order),
            'actual_weight_kg' => $order['actual_weight_kg'] === null ? null : round((float) $order['actual_weight_kg'], 3),
            'amount'     => round($amount, 2),
            'currency'   => 'EUR',
        ];
    }

    /**
     * Starts the payment of an order: new 'pending' row + init in MockGateway.
     *
     * @param string $outcome only for rto_fee: what happens after paying ('deliver' | 'return')
     * @return array{payment_id: int, payment_url: ?string, already_paid: bool}
     */
    public function start(int $orderId, string $type, array $user, string $outcome = 'deliver'): array
    {
        $type = self::type($type);
        if (($user['role'] ?? '') !== 'client') {
            throw new PaymentForbiddenException('Only the client of the order can pay it.');
        }
        $order = $this->ownOrder($orderId, $user);
        $this->checkPayable($order, $type);
        if ($type === 'rto_fee' && !in_array($outcome, ['deliver', 'return'], true)) {
            throw new InvalidArgumentException('Choose deliver or return.');
        }

        // An earlier attempt may have been paid in another tab: ask before starting again.
        $reuse = null;
        foreach ($this->dao->findPending($orderId, $type) as $old) {
            if ($old->gatewayPaymentId === null) {
                $reuse = $reuse ?? $old;           // e.g. the rto_fee created by ReweightDAO
                continue;
            }
            try {
                $state = $this->confirm($old->id);
            } catch (GatewayException $e) {
                // MockGateway does not accept that id (e.g. seed_pay_… of the seed): drop that attempt
                $state = ['status' => 'cancelled'];
            }
            if ($state['status'] === 'succeeded') {
                return ['payment_id' => $old->id, 'payment_url' => null, 'already_paid' => true];
            }
            $this->dao->close($old->id, 'cancelled');   // the client gave up on that URL
        }

        $amount = $type === 'order' ? (float) $order['price_total'] : (float) $order['rto_amount_due'];
        $paymentId = $reuse !== null ? $reuse->id : $this->dao->create($orderId, $type, $amount, 'EUR');
        $payment = $this->dao->findById($paymentId);

        try {
            $description = 'Relay order #' . $payment->orderId . ($type === 'rto_fee' ? ' (RTO fee)' : '');
            $answer = $this->gateway()->init($payment->amount, $payment->currency, $description);
        } catch (Throwable $e) {
            $this->dao->close($paymentId, 'failed');
            throw $e;
        }
        $this->dao->attachGateway($paymentId, $answer['payment_id'], $answer['payment_url']);

        $_SESSION[self::SESSION_KEY] = $paymentId;
        if ($type === 'rto_fee') {
            $_SESSION['wp1_rto_outcome'][$paymentId] = $outcome;
        }
        return ['payment_id' => $paymentId, 'payment_url' => $answer['payment_url'], 'already_paid' => false];
    }

    /**
     * Asks MockGateway (verify) how a pending payment ended and saves it.
     * Safe to call many times: a payment that is no longer pending is
     * only read. $user null = internal call (payment-return.php).
     *
     * @return array Payment::toArray() + order_status, order_paid_at
     */
    public function confirm(int $paymentId, ?array $user = null): array
    {
        $payment = $this->payment($paymentId, $user);

        if ($payment->isPending() && $payment->gatewayPaymentId !== null) {
            try {
                $result = $this->gateway()->verify($payment->gatewayPaymentId);
                $status = $result['status'];
                if ($status === 'succeeded' && !self::sameAmount($result['amount'], $payment)) {
                    error_log("PaymentService: amount of payment {$payment->id} differs from MockGateway ({$result['amount']}).");
                    $status = 'failed';
                }
            } catch (GatewayNotFoundException $e) {
                $status = 'cancelled';             // e.g. the ids of the seed (seed_pay_…)
            }

            if ($status === 'succeeded') {
                if ($this->dao->markSucceeded($payment) && $payment->type === 'rto_fee') {
                    $this->releaseRto($payment);
                }
            } elseif ($status !== 'pending') {
                $this->dao->close($payment->id, $status);
            }
            $payment = $this->dao->findById($payment->id);
        }
        return $this->state($payment);
    }

    /** The payment as it is in the database, without calling MockGateway. */
    public function find(int $paymentId, array $user): array
    {
        return $this->state($this->payment($paymentId, $user));
    }

    /** What client-orders.html needs: orders still to pay and orders already paid. */
    public function clientSummary(array $user): array
    {
        if (($user['role'] ?? '') !== 'client') {
            throw new PaymentForbiddenException('Only clients have orders to pay.');
        }
        return [
            'unpaid' => $this->dao->findUnpaidByClient((int) $user['id']),
            'paid'   => $this->dao->findPaidOrderIds((int) $user['id']),
        ];
    }

    /* ---------- helpers ---------- */

    /**
     * Lines of the "Pay RTO fee" pop-up (WP4): the extra charged weight
     * at the order's rate per kg, plus the trip back at its rate per km.
     * Same maths as ReweightService; the weight line is what is left of
     * rto_amount_due after the return trip, so both lines add up to it.
     */
    private function rtoBreakdown(array $order): array
    {
        $km = (float) $order['distance_km'];
        $rateKm = (float) $order['rate_km'];
        $rateKg = (float) $order['rate_kg'];
        $actual = (float) ($order['actual_weight_kg'] ?? 0);
        $newChargeable = max($actual, (float) $order['volume_m3'] * PricingService::VOLUMETRIC_FACTOR);
        $returnFee = round($km * $rateKm, 2);
        return [
            'old_chargeable_kg' => round((float) $order['chargeable_weight_kg'], 3),
            'new_chargeable_kg' => round($newChargeable, 3),
            'rate_kg'           => round($rateKg, 2),
            'weight_cost'       => round(max(0, (float) $order['rto_amount_due'] - $returnFee), 2),
            'return_km'         => round($km, 2),
            'rate_km'           => round($rateKm, 2),
            'return_fee'        => $returnFee,
        ];
    }

    private function gateway(): MockGatewayClient
    {
        if ($this->gateway === null) {
            $this->gateway = new MockGatewayClient((array) Config::get('mockgateway', []));
        }
        return $this->gateway;
    }

    private function ownOrder(int $orderId, array $user): array
    {
        $order = $this->dao->findOrder($orderId);
        if ($order === null) {
            throw new OutOfBoundsException('Order not found.');
        }
        $role = $user['role'] ?? '';
        if ($role !== 'admin' && !($role === 'client' && (int) $order['client_id'] === (int) ($user['id'] ?? 0))) {
            throw new PaymentForbiddenException('You can only pay your own orders.');
        }
        return $order;
    }

    private function checkPayable(array $order, string $type): void
    {
        if ($type === 'order') {
            if ($order['paid_at'] !== null) {
                throw new DomainException('This order is already paid.');
            }
            if ($order['status'] !== 'pending') {
                throw new DomainException('Only pending orders can be paid.');
            }
        } elseif ($order['status'] !== 'rto_hold' || $order['rto_amount_due'] === null) {
            throw new DomainException('This order has no extra amount to pay.');
        }
    }

    private function payment(int $paymentId, ?array $user): Payment
    {
        $payment = $this->dao->findById($paymentId);
        if ($payment === null) {
            throw new OutOfBoundsException('Payment not found.');
        }
        if ($user !== null) {
            $this->ownOrder($payment->orderId, $user);   // 403 when it is not theirs
        }
        return $payment;
    }

    private function state(Payment $payment): array
    {
        $order = $this->dao->findOrder($payment->orderId);
        return $payment->toArray() + [
            'order_status'  => $order['status'] ?? null,
            'order_paid_at' => isset($order['paid_at']) ? str_replace(' ', 'T', $order['paid_at']) : null,
        ];
    }

    /** WP4: after the rto_fee is paid the order leaves rto_hold. */
    private function releaseRto(Payment $payment): void
    {
        $outcome = $_SESSION['wp1_rto_outcome'][$payment->id] ?? 'deliver';
        $file = __DIR__ . '/ReweightService.php';
        if (!is_file($file)) {
            return;
        }
        require_once $file;
        try {
            ReweightService::release($payment->orderId, $outcome, null);
        } catch (Throwable $e) {
            // the payment is saved; the client can still choose in api/reweigh.php
            error_log('PaymentService: release of order ' . $payment->orderId . ' failed: ' . $e->getMessage());
        }
    }

    /** MockGateway may answer in cents ("534", "534.00") or in euros ("5.34"). */
    private static function sameAmount(?string $gatewayAmount, Payment $payment): bool
    {
        if ($gatewayAmount === null || !is_numeric($gatewayAmount)) {
            return true;   // the template does not send it
        }
        $value = (float) $gatewayAmount;
        return abs($value - $payment->amountInCents()) < 0.5 || abs($value - $payment->amount) < 0.005;
    }

    private static function type(string $type): string
    {
        if (!in_array($type, Payment::TYPES, true)) {
            throw new InvalidArgumentException('type must be order or rto_fee.');
        }
        return $type;
    }

    private static function place(?string $name, $lat, $lng): array
    {
        return ['name' => $name, 'lat' => (float) $lat, 'lng' => (float) $lng];
    }
}
