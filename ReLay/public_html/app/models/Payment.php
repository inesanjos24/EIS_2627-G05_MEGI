<?php
/**
 * Payment — one payment of an order (table `payments`, WP1).
 *
 *   type    'order'   the price of the order, paid when it is created
 *           'rto_fee' the extra amount after a re-weighting (WP4)
 *   status  pending → succeeded | failed | cancelled
 *
 * "Paid" is never a status of the order: when an 'order' payment
 * succeeds, orders.paid_at is filled and the order stays 'pending'
 * until a courier accepts it (ck_orders_paid in 01_schema.sql).
 *
 * Plain entity: the SQL is in PaymentDAO, the rules in PaymentService.
 */
class Payment
{
    public const TYPES = ['order', 'rto_fee'];
    public const STATUSES = ['pending', 'succeeded', 'failed', 'cancelled'];

    public int $id;
    public int $orderId;
    public string $type;
    public string $status;
    public float $amount;
    public string $currency;
    public ?string $gatewayPaymentId;
    public ?string $paymentUrl;
    public ?string $createdAt;
    public ?string $paidAt;

    public static function fromRow(array $row): self
    {
        $p = new self();
        $p->id = (int) $row['id'];
        $p->orderId = (int) $row['order_id'];
        $p->type = (string) $row['type'];
        $p->status = (string) $row['status'];
        $p->amount = (float) $row['amount'];
        $p->currency = (string) ($row['currency'] ?? 'EUR');
        $p->gatewayPaymentId = $row['gateway_payment_id'] ?? null;
        $p->paymentUrl = $row['payment_url'] ?? null;
        $p->createdAt = $row['created_at'] ?? null;
        $p->paidAt = $row['paid_at'] ?? null;
        return $p;
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    /** Amount in cents, as MockGateway (Stripe template) wants it: 5.34 → 534 */
    public function amountInCents(): int
    {
        return (int) round($this->amount * 100);
    }

    /** Shape sent to the browser in {"data": …} (no payment URL: it is only used once). */
    public function toArray(): array
    {
        return [
            'payment_id' => $this->id,
            'order_id'   => $this->orderId,
            'type'       => $this->type,
            'status'     => $this->status,
            'amount'     => round($this->amount, 2),
            'currency'   => $this->currency,
            'reference'  => $this->gatewayPaymentId,
            'created_at' => self::iso($this->createdAt),
            'paid_at'    => self::iso($this->paidAt),
        ];
    }

    private static function iso(?string $datetime): ?string
    {
        return $datetime === null ? null : str_replace(' ', 'T', $datetime);
    }
}
