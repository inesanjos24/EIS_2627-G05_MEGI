<?php
/**
 * Alert — one alert as one user sees it (tables `alerts` +
 * `alert_recipients`, 01_schema.sql).
 *
 *   vehicle alerts  insurance_expired, inspection_expired,
 *                   insurance_expiring, inspection_expiring,
 *                   certificate_submitted (new certificates to validate)
 *   order alerts    order_accepted, order_rto, delivery_failed
 *
 * The title and the line under it are written when the alert is read
 * (Figma, Document alerts): they depend on today's date ("expires in 2
 * days", "Uploaded today at 14:32"). `text` keeps the message stored
 * when the alert was created.
 *
 * Plain entity: the SQL is in AlertDAO, the rules in AlertService.
 */
class Alert
{
    /** colour of the row (alert-row red / amber / blue) and its badge */
    private const LOOK = [
        'insurance_expired'     => ['red',   'Expired'],
        'inspection_expired'    => ['red',   'Expired'],
        'insurance_expiring'    => ['amber', 'Expiring'],
        'inspection_expiring'   => ['amber', 'Expiring'],
        'certificate_submitted' => ['blue',  'New'],
        'order_rto'             => ['red',   'On hold'],
        'delivery_failed'       => ['amber', 'Failed'],
        'order_accepted'        => ['blue',  'Accepted'],
    ];

    private const DOC_NAMES = ['insurance' => 'Insurance', 'inspection' => 'Inspection'];

    public int $id;
    public string $type;
    public string $typeLabel;
    public ?int $vehicleId;
    public ?int $orderId;
    public string $message;
    public string $createdAt;
    public bool $isRead;
    public ?string $readAt;
    public ?string $plate;
    public ?string $vehicleType;
    public ?string $vehicleStatus;
    public ?string $courierName;
    public ?int $courierId;
    /** current expiry date of the document the alert is about */
    public ?string $expiryDate = null;
    /** certificate_submitted: the new certificates (insurance / inspection) and when the last one came */
    public array $newDocs = [];
    public ?string $newDocsAt = null;

    public static function fromRow(array $row): self
    {
        $a = new self();
        $a->id = (int) $row['id'];
        $a->type = (string) $row['alert_type'];
        $a->typeLabel = (string) ($row['type_label'] ?? $row['alert_type']);
        $a->vehicleId = $row['vehicle_id'] !== null ? (int) $row['vehicle_id'] : null;
        $a->orderId = $row['order_id'] !== null ? (int) $row['order_id'] : null;
        $a->message = (string) $row['message'];
        $a->createdAt = (string) $row['created_at'];
        $a->isRead = (int) ($row['is_read'] ?? 0) === 1;
        $a->readAt = $row['read_at'] ?? null;
        $a->plate = $row['plate'] ?? null;
        $a->vehicleType = $row['vehicle_type'] ?? null;
        $a->vehicleStatus = $row['vehicle_status'] ?? null;
        $a->courierName = $row['courier_name'] ?? null;
        $a->courierId = isset($row['courier_id']) ? (int) $row['courier_id'] : null;
        $doc = self::document($a->type);
        if ($doc !== null) {
            $a->expiryDate = $row[$doc . '_expiry_date'] ?? null;
        }
        if (!empty($row['new_docs'])) {
            $a->newDocs = array_values(array_intersect(['insurance', 'inspection'], explode(',', $row['new_docs'])));
        }
        $a->newDocsAt = $row['new_docs_at'] ?? null;
        return $a;
    }

    /** 'insurance' | 'inspection' | null */
    public static function document(string $type): ?string
    {
        if (strpos($type, 'insurance_') === 0) {
            return 'insurance';
        }
        if (strpos($type, 'inspection_') === 0) {
            return 'inspection';
        }
        return null;
    }

    /**
     * Shape sent to the browser. $forCourier: the courier reads "Your Moto
     * 45-ZZ-11 — …", staff read the plate and the courier's name.
     */
    public function toArray(bool $forCourier = false): array
    {
        [$level, $badge] = self::LOOK[$this->type] ?? ['blue', 'Alert'];
        $days = null;
        if ($this->expiryDate !== null) {
            $days = (int) (new DateTimeImmutable('today'))->diff(new DateTimeImmutable($this->expiryDate))->format('%r%a');
        }

        return [
            'id'          => $this->id,
            'type'        => $this->type,
            'type_label'  => $this->typeLabel,
            'kind'        => $this->vehicleId !== null ? 'documents' : 'orders',
            'level'       => $level,
            'badge'       => $badge,
            'title'       => $this->title($forCourier, $days),
            'detail'      => $this->detail($forCourier),
            'text'        => $this->message,
            'is_read'     => $this->isRead,
            'read_at'     => self::iso($this->readAt),
            'created_at'  => self::iso($this->createdAt),
            'document'    => self::document($this->type),
            'new_documents' => $this->newDocs,
            'expiry_date' => $this->expiryDate,
            'days_left'   => $days,
            'vehicle'     => $this->vehicleId === null ? null : [
                'id'      => $this->vehicleId,
                'plate'   => $this->plate,
                'type'    => $this->vehicleType,
                'status'  => $this->vehicleStatus,
                'courier' => $this->courierName,
            ],
            'order_id'    => $this->orderId,
        ];
    }

    /** First line (Figma): "Insurance expired — Van AA-12-BC (João Silva)" … */
    private function title(bool $forCourier, ?int $days): string
    {
        $vehicle = trim(($this->vehicleType ?? '') . ' ' . ($this->plate ?? ''));
        $doc = self::document($this->type);
        $docName = $doc !== null ? self::DOC_NAMES[$doc] : '';
        $courier = $this->courierName !== null ? ' (' . $this->courierName . ')' : '';

        switch ($this->type) {
            case 'insurance_expired':
            case 'inspection_expired':
                return $forCourier
                    ? 'Your ' . $vehicle . ' — ' . strtolower($docName) . ' certificate expired'
                    : $docName . ' expired — ' . $vehicle . $courier;
            case 'insurance_expiring':
            case 'inspection_expiring':
                return $forCourier
                    ? 'Your ' . $vehicle . ' — ' . strtolower($docName) . ' ' . self::expiresIn($days)
                    : $docName . ' ' . self::expiresIn($days) . ' — ' . $vehicle . $courier;
            case 'certificate_submitted':
                $docs = $this->newDocs ?: ['insurance'];
                $names = implode(' and ', array_map(function (string $d): string { return strtolower(self::DOC_NAMES[$d]); }, $docs));
                return 'New ' . $names . ' certificate' . (count($docs) > 1 ? 's' : '') . ' uploaded — ' . $vehicle;
            case 'order_accepted':
                return 'Order accepted';
            case 'order_rto':
                return 'Order #' . $this->orderId . ' on hold (RTO)';
            case 'delivery_failed':
                return 'Delivery attempt failed — order #' . $this->orderId;
        }
        return $this->typeLabel;
    }

    /** Second line (Figma): "Expired on 01/12/2026 • vehicle blocked from new routes" … */
    private function detail(bool $forCourier): string
    {
        switch ($this->type) {
            case 'insurance_expired':
            case 'inspection_expired':
                $line = 'Expired on ' . self::date($this->expiryDate);
                if ($this->vehicleStatus === 'blocked') {
                    $line .= $forCourier ? ' • upload a new certificate to use the vehicle again'
                                         : ' • vehicle blocked from new routes';
                }
                return $line;
            case 'insurance_expiring':
            case 'inspection_expiring':
                return 'Deadline: ' . self::date($this->expiryDate);
            case 'certificate_submitted':
                $at = $this->newDocsAt ?? $this->createdAt;
                return 'Uploaded ' . self::when($at) . ($this->courierName !== null ? ' by ' . $this->courierName : '');
        }
        return $this->message;   // order alerts: the message says it all
    }

    private static function expiresIn(?int $days): string
    {
        if ($days === null) {
            return 'expires soon';
        }
        if ($days <= 0) {
            return 'expires today';
        }
        return 'expires in ' . $days . ($days === 1 ? ' day' : ' days');
    }

    /** "today at 14:32" / "yesterday at 09:10" / "on 05/12/2026 at 14:32" */
    private static function when(string $datetime): string
    {
        $d = new DateTimeImmutable($datetime);
        $today = new DateTimeImmutable('today');
        $day = $d->setTime(0, 0);
        if ($day == $today) {
            return 'today at ' . $d->format('H:i');
        }
        if ($day == $today->modify('-1 day')) {
            return 'yesterday at ' . $d->format('H:i');
        }
        return 'on ' . $d->format('d/m/Y') . ' at ' . $d->format('H:i');
    }

    private static function date(?string $value): string
    {
        return $value === null ? '—' : (new DateTimeImmutable($value))->format('d/m/Y');
    }

    private static function iso(?string $datetime): ?string
    {
        return $datetime === null ? null : str_replace(' ', 'T', $datetime);
    }
}
