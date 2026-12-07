<?php
require_once __DIR__ . '/../dal/OrderDAO.php';
require_once __DIR__ . '/PricingService.php';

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

    private function roadKm(array $a, array $b, ?float $fromMap): float
    {
        $straight = self::straightKm($a, $b);
        $url = self::OSRM_URL . sprintf('%F,%F;%F,%F', $a['lng'], $a['lat'], $b['lng'], $b['lat']) . '?overview=false';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8]);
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
