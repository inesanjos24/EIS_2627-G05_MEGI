<?php
/**
 * DispatchProposal — one offer of an order to one courier (WP3,
 * table `dispatch_proposals`).
 *
 *   status  pending → accepted | declined | expired
 *   expires_at = created_at + 60 s (the response window)
 *
 * UNIQUE (order_id, courier_id): a courier is never offered the same
 * order twice, so declining or letting it expire moves it to the next one.
 *
 * Plain entity: the SQL is in DispatchDAO, the rules in DispatchService.
 */
class DispatchProposal
{
    public const STATUSES = ['pending', 'accepted', 'declined', 'expired'];

    public int $id;
    public int $orderId;
    public int $courierId;
    public string $status;
    public float $distanceKm;
    public string $createdAt;
    public string $expiresAt;
    public ?string $respondedAt;
    public int $secondsLeft;
    /** what the pop-up shows about the order (only for the courier's open proposal) */
    public array $order = [];
    public ?string $courierName = null;

    public static function fromRow(array $row): self
    {
        $p = new self();
        $p->id = (int) $row['id'];
        $p->orderId = (int) $row['order_id'];
        $p->courierId = (int) $row['courier_id'];
        $p->status = (string) $row['status'];
        $p->distanceKm = (float) $row['distance_km'];
        $p->createdAt = (string) $row['created_at'];
        $p->expiresAt = (string) $row['expires_at'];
        $p->respondedAt = $row['responded_at'] ?? null;
        $p->secondsLeft = max(0, (int) ($row['seconds_left'] ?? 0));
        $p->courierName = $row['courier_name'] ?? null;
        if (isset($row['origin_lat'])) {
            $p->order = [
                'id'          => (int) $row['order_id'],
                'pickup'      => ['name' => $row['origin_name'], 'lat' => (float) $row['origin_lat'], 'lng' => (float) $row['origin_lng']],
                'dropoff'     => ['name' => $row['dest_name'], 'lat' => (float) $row['dest_lat'], 'lng' => (float) $row['dest_lng']],
                'route_km'    => round((float) $row['route_km'], 2),
                'weight_kg'   => round((float) $row['declared_weight_kg'], 3),
                'volume_m3'   => round((float) $row['volume_m3'], 4),
                'items'       => (int) ($row['items'] ?? 0),
                'paid_at'     => self::iso($row['paid_at'] ?? null),
            ];
        }
        return $p;
    }

    public function isOpen(): bool
    {
        return $this->status === 'pending' && $this->secondsLeft > 0;
    }

    /** Shape sent to the browser in {"data": …}. */
    public function toArray(): array
    {
        $out = [
            'id'                    => $this->id,
            'order_id'              => $this->orderId,
            'status'                => $this->status,
            'distance_to_pickup_km' => round($this->distanceKm, 2),
            'created_at'            => self::iso($this->createdAt),
            'expires_at'            => self::iso($this->expiresAt),
            'responded_at'          => self::iso($this->respondedAt),
            'seconds_left'          => $this->status === 'pending' ? $this->secondsLeft : 0,
        ];
        if ($this->courierName !== null) {
            $out['courier'] = ['id' => $this->courierId, 'name' => $this->courierName];
        }
        if ($this->order) {
            $out['order'] = $this->order;
        }
        return $out;
    }

    private static function iso(?string $datetime): ?string
    {
        return $datetime === null ? null : str_replace(' ', 'T', $datetime);
    }
}
