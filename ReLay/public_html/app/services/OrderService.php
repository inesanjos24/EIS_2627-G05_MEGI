<?php
require_once __DIR__ . '/../dal/OrderDAO.php';
require_once __DIR__ . '/PricingService.php';
require_once __DIR__ . '/UploadService.php';

class OrderValidationException extends InvalidArgumentException
{
    private array $errors;

    public function __construct(array $errors)
    {
        parent::__construct(reset($errors));
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

class OrderService
{
    public const OSRM_URL = 'https://router.project-osrm.org/route/v1/driving/';

    public const MAX_QTY = 999;

    private OrderDAO $dao;

    public function __construct(?OrderDAO $dao = null)
    {
        $this->dao = $dao ?? new OrderDAO();
    }

    /** The client's orders, in the shape js/client.js draws (the same as js/data.js). */
    public function listForClient(array $client): array
    {
        $clientId = (int) $client['id'];
        $items = $this->dao->findItemsByClient($clientId);
        $attempts = $this->dao->findAttemptsByClient($clientId);
        $locations = $this->dao->findLastLocationsByClient($clientId);

        $list = [];
        foreach ($this->dao->findByClient($clientId) as $o) {
            $id = (int) $o['id'];
            $list[] = self::shape($o, $items[$id] ?? [], $attempts[$id] ?? null, $locations[$id] ?? null);
        }
        return $list;
    }

    /** One order for the public Track order page (no client data), or null. */
    public function track(int $orderId): ?array
    {
        $o = $this->dao->findForTracking($orderId);
        if ($o === null) {
            return null;
        }
        return self::shape($o, $this->dao->findItemsOfOrder($orderId),
                           $this->dao->findAttemptsOfOrder($orderId), $this->dao->findLastLocationOfOrder($orderId));
    }

    /**
     * Sends the e-POD image (signature or photo) of one of the client's orders.
     * The files are saved by the courier's delivery (DeliveryService, Inês).
     */
    public function sendProof(array $client, int $orderId, string $file): void
    {
        $proof = $this->dao->findProofFiles($orderId);
        if ($proof === null || (int) $proof['client_id'] !== (int) $client['id']) {
            throw new OutOfBoundsException('This proof of delivery was not found.');
        }
        $kind = $file === 'photo' ? 'photo' : 'signature';
        $path = $proof[$kind . '_file'];
        if ($path === null) {
            throw new OutOfBoundsException('This proof of delivery has no ' . $kind . '.');
        }
        UploadService::send($path, 'epod-' . $orderId . '-' . $kind);   // sends the image and stops
    }

    private static function shape(array $o, array $items, ?array $attempts, ?array $location): array
    {
        $order = [
            'id'         => (int) $o['id'],
            'status'     => $o['status'],
            'paid'       => $o['paid_at'] !== null,
            'created_at' => self::when($o['created_at']),
            'updated'    => self::when($o['updated_at'] ?? $o['created_at']),
            'started'    => self::when($o['started_at']),
            'closed_at'  => self::when($o['closed_at'] ?? $o['updated_at'] ?? $o['created_at']),
            'origin'     => ['name' => $o['origin_name'], 'lat' => (float) $o['origin_lat'], 'lng' => (float) $o['origin_lng']],
            'dest'       => ['name' => $o['dest_name'], 'lat' => (float) $o['dest_lat'], 'lng' => (float) $o['dest_lng']],
            'items'      => $items,
            'courier'    => $o['courier_name'],
            'vehicle'    => $o['license_plate'] ? $o['vehicle_type'] . ' · ' . $o['license_plate'] : null,
        ];
        if ($o['estimated_delivery_at'] !== null) {
            $order['eta'] = self::when($o['estimated_delivery_at']);
        }
        if ($o['pod_type'] !== null) {
            $order['epod'] = $o['pod_type'];
            // which images exist (the client opens them through api/orders.php?epod=…)
            $order['epod_files'] = ['signature' => (bool) $o['pod_signature'], 'photo' => (bool) $o['pod_photo']];
        }
        if ($attempts) {
            $order['attempts'] = array_map([self::class, 'attemptText'], $attempts);
        }
        if ($location) {
            $order['lastLocation'] = ['lat' => (float) $location['courier_lat'], 'lng' => (float) $location['courier_lng'],
                                      'place' => $location['place'], 'at' => substr($location['answered_at'], 11, 5)];
        }
        if ($o['status'] === 'rto_hold') {
            $order['declaredKg'] = (float) $o['declared_weight_kg'];
            $order['measuredKg'] = $o['actual_weight_kg'] === null ? null : (float) $o['actual_weight_kg'];
            $order['rtoAmount'] = $o['rto_amount_due'] === null ? null : (float) $o['rto_amount_due'];
        }
        return $order;
    }

    public function create(array $input, array $client): array
    {
        $errors = [];
        $origin = self::point($input['origin'] ?? null);
        $dest = self::point($input['dest'] ?? null);
        if ($origin === null) {
            $errors['origin'] = 'Origin needs a valid latitude (-90 to 90) and longitude (-180 to 180).';
        }
        if ($dest === null) {
            $errors['dest'] = 'Destination needs a valid latitude (-90 to 90) and longitude (-180 to 180).';
        }
        if ($origin && $dest && abs($origin['lat'] - $dest['lat']) < 1e-6 && abs($origin['lng'] - $dest['lng']) < 1e-6) {
            $errors['dest'] = 'Origin and destination must be different.';
        }

        $qty = [];
        foreach ((array) ($input['items'] ?? []) as $item) {
            $ref = is_array($item) ? trim((string) ($item['ref'] ?? '')) : '';
            $n = is_array($item) ? filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT) : false;
            if ($ref === '' || $n === false || $n < 1 || $n > self::MAX_QTY) {
                $errors['items'] = 'Each product needs a reference and a quantity between 1 and ' . self::MAX_QTY . '.';
                continue;
            }
            $qty[$ref] = ($qty[$ref] ?? 0) + $n;
        }
        if (!$qty && !isset($errors['items'])) {
            $errors['items'] = 'Add at least one product to the order.';
        }
        $products = $this->dao->findClientProducts((int) $client['id'], array_keys($qty));
        $missing = array_diff(array_keys($qty), array_keys($products));
        if ($missing && !isset($errors['items'])) {
            $errors['items'] = 'Unknown product: ' . implode(', ', $missing) . '.';
        }
        if ($errors) {
            throw new OrderValidationException($errors);
        }

        $kg = 0.0;
        $m3 = 0.0;
        $lines = [];
        foreach ($qty as $ref => $n) {
            $p = $products[$ref];
            $kg += $n * (float) $p['weight_kg'];
            $m3 += $n * (float) $p['volume_m3'];
            $lines[] = ['product_id' => (int) $p['id'], 'quantity' => $n];
        }

        $km = $this->roadKm($origin, $dest, PricingService::toNumber($input['distance_km'] ?? null));
        $rates = PricingService::currentRates();
        $quote = PricingService::quote($km, $kg, $m3, $rates);

        $id = $this->dao->create([
            'client_id'            => (int) $client['id'],
            'origin_name'          => $origin['name'],
            'origin_lat'           => $origin['lat'],
            'origin_lng'           => $origin['lng'],
            'dest_name'            => $dest['name'],
            'dest_lat'             => $dest['lat'],
            'dest_lng'             => $dest['lng'],
            'distance_km'          => $quote['distance_km'],
            'declared_weight_kg'   => round($kg, 3),
            'volume_m3'            => round($m3, 4),
            'chargeable_weight_kg' => $quote['chargeable_weight_kg'],
            'fee_base'             => $rates->feeBase,
            'rate_km'              => $rates->rateKm,
            'rate_kg'              => $rates->rateKg,
            'price_total'          => $quote['total'],
        ], $lines);

        return ['id' => $id, 'status' => 'pending', 'paid' => false] + $quote;
    }

    /** "Today, 10:50" or "02/10/2026 · 10:20", as in js/data.js */
    private static function when(?string $datetime): ?string
    {
        if ($datetime === null) {
            return null;
        }
        $t = strtotime($datetime);
        return date('Y-m-d', $t) === date('Y-m-d') ? 'Today, ' . date('H:i', $t) : date('d/m/Y · H:i', $t);
    }

    private static function attemptText(array $a): string
    {
        $reasons = ['client_not_home' => 'recipient not available', 'wrong_address' => 'wrong address',
                    'refused_by_client' => 'refused by the recipient'];
        $what = (int) $a['attempt_number'] === 1 ? 'order returned to the list' : 'order cancelled';
        return date('d/m · H:i', strtotime($a['attempted_at'])) . ' — ' . ($reasons[$a['reason']] ?? $a['reason']) . ', ' . $what;
    }

    private function roadKm(array $a, array $b, ?float $fromMap): float
    {
        $straight = self::straightKm($a, $b);
        $url = self::OSRM_URL . sprintf('%F,%F;%F,%F', $a['lng'], $a['lat'], $b['lng'], $b['lat']) . '?overview=false';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            // the public OSRM server answers 403 to requests without a User-Agent
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8,
                                    CURLOPT_USERAGENT => 'Relay-EIS-FEUP']);
            $raw = curl_exec($ch);
            curl_close($ch);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (isset($data['routes'][0]['distance'])) {
                return round(max($straight, $data['routes'][0]['distance'] / 1000), 2);
            }
        }
        error_log('OrderService: OSRM did not answer, using the distance of the map.');
        return round(max($straight, (float) $fromMap), 2);
    }

    private static function straightKm(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($h)));
    }

    private static function point($p): ?array
    {
        if (!is_array($p)) {
            return null;
        }
        $lat = PricingService::toNumber($p['lat'] ?? null);
        $lng = PricingService::toNumber($p['lng'] ?? null);
        if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            return null;
        }
        $name = trim((string) ($p['name'] ?? ''));
        if ($name === '' || $name === 'Selected point') {
            $name = null;
        }
        return ['lat' => round($lat, 6), 'lng' => round($lng, 6), 'name' => $name === null ? null : mb_substr($name, 0, 120)];
    }
}
