<?php
/**
 * Payment — one payment of an order: type 'order' or 'rto_fee' (WP4),
 * status pending → succeeded | failed | cancelled. A paid order only gets
 * orders.paid_at and stays 'pending' until a courier accepts it.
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

    /** 5.34 → 534 (some templates answer in cents) */
    public function amountInCents(): int
    {
        return (int) round($this->amount * 100);
    }

    /** Data sent to the browser (without the payment URL). */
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
