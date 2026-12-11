<?php
require_once __DIR__ . '/../dal/RouteDAO.php';
require_once __DIR__ . '/../dal/VehicleDAO.php';
require_once __DIR__ . '/../core/GeoService.php';

/**
 * A rule of the route pooling that is not met. The endpoint answers with
 * $status (422 by default) and the message.
 */
class RouteValidationException extends InvalidArgumentException
{
    private int $status;

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message);
        $this->status = $status;
    }

    public function getStatus(): int { return $this->status; }
}

/**
 * RouteService
 * WP2 route pooling (BLL).
 *
 *   available($courierId)         active vehicle + orders that can go into a route
 *   create($courierId, $orderIds) one route with several orders (in one transaction)
 *   activeRoute($courierId)       the planned or running route, with its stops
 *   start($courierId)             the courier leaves: route and orders 'in_progress'
 *
 * Rule of the statement: the total weight (kg) and volume (m³) of the pooled
 * orders can't be above the limits of the vehicle type of the active vehicle.
 */
class RouteService
{
    public const MAX_STOPS = 10;

    /** Active vehicle and the orders the courier can choose. */
    public static function available(int $courierId): array
    {
        $vehicle = (new VehicleDAO())->findActive($courierId);
        return [
            'vehicle' => $vehicle ? self::vehicleSummary($vehicle) : null,
            'orders'  => array_map([self::class, 'orderSummary'], (new RouteDAO())->findAvailable($courierId)),
        ];
    }

    /**
     * Creates a route with the chosen orders.
     * @param mixed $orderIds the ids sent by the page, e.g. [1044, 1046]
     */
    public static function create(int $courierId, $orderIds): array
    {
        // 1. the ids: whole numbers, no repeats, 1 to 10 orders
        $ids = is_array($orderIds) ? array_values(array_unique(array_map('intval', $orderIds))) : [];
        $ids = array_values(array_filter($ids, function ($id) { return $id > 0; }));
        if (!$ids) {
            throw new RouteValidationException('Select at least one order.');
        }
        if (count($ids) > self::MAX_STOPS) {
            throw new RouteValidationException('A route can have at most ' . self::MAX_STOPS . ' orders.');
        }

        // 2. the active vehicle must be approved and with valid documents
        $vehicle = (new VehicleDAO())->findActive($courierId);
        if ($vehicle === null) {
            throw new RouteValidationException('Choose your active vehicle first (My vehicles).');
        }
        $today = date('Y-m-d');
        if ($vehicle['status'] !== 'approved'
            || $vehicle['insurance_expiry_date'] < $today || $vehicle['inspection_expiry_date'] < $today) {
            throw new RouteValidationException(
                'Your active vehicle ' . $vehicle['license_plate'] . ' can\'t take orders: it needs Staff approval and valid documents.');
        }

        $dao = new RouteDAO();
        $dao->begin();
        try {
            // 3. one route at a time
            if ($dao->findActiveRoute($courierId)) {
                throw new RouteValidationException('Finish your current route before starting a new one.');
            }

            // 4. lock the chosen orders; all of them must still be available
            $orders = $dao->lockAvailable($ids, $courierId);
            if (count($orders) !== count($ids)) {
                $found = array_map(function ($o) { return (int) $o['id']; }, $orders);
                $missing = array_diff($ids, $found);
                throw new RouteValidationException(
                    'Order #' . implode(', #', $missing) . ' is no longer available. Refresh the list.');
            }

            // 5. the rule: totals against the limits of the vehicle type
            $kg = 0.0;
            $m3 = 0.0;
            foreach ($orders as $o) {
                $kg += (float) $o['weight_kg'];
                $m3 += (float) $o['volume_m3'];
            }
            $maxKg = (float) $vehicle['limit_weight_kg'];
            $maxM3 = (float) $vehicle['limit_vol_m3'];
            if ($kg > $maxKg || $m3 > $maxM3) {
                throw new RouteValidationException(sprintf(
                    'These orders weigh %s kg and take %s m³, but a %s carries at most %s kg and %s m³. Remove some orders.',
                    self::fmt($kg), self::fmt($m3), $vehicle['type_name'], self::fmt($maxKg), self::fmt($maxM3)));
            }

            // 6. stops in delivery order and road distance (OSRM)
            $orders = self::deliveryOrder($orders);
            $km = GeoService::routeKm(self::waypoints($orders));

            // 7. save the route, its numbered stops and give the orders to the courier
            $routeId = $dao->insertRoute($courierId, (int) $vehicle['id'], $kg, $m3, $km);
            foreach ($orders as $i => $o) {
                $dao->insertStop($routeId, (int) $o['id'], $i + 1);
                $dao->assignOrder((int) $o['id'], $courierId, (int) $vehicle['id']);
            }
            $dao->commit();
        } catch (Throwable $e) {
            $dao->rollBack();
            throw $e;
        }
        return self::activeRoute($courierId);
    }

    /** The planned or running route with its stops and map points (null if none). */
    public static function activeRoute(int $courierId): ?array
    {
        $dao = new RouteDAO();
        $route = $dao->findActiveRoute($courierId);
        if ($route === null) {
            return null;
        }
        $stops = $dao->findStops((int) $route['id']);
        return [
            'id'          => (int) $route['id'],
            'status'      => $route['status'],
            'vehicle'     => [
                'id'              => (int) $route['vehicle_id'],
                'license_plate'   => $route['license_plate'],
                'type'            => $route['type_name'],
                'limit_weight_kg' => (float) $route['limit_weight_kg'],
                'limit_vol_m3'    => (float) $route['limit_vol_m3'],
            ],
            'total_weight_kg' => (float) $route['total_weight_kg'],
            'total_vol_m3'    => (float) $route['total_vol_m3'],
            'distance_km'     => $route['distance_km'] === null ? null : (float) $route['distance_km'],
            'created_at'      => $route['created_at'],
            'started_at'      => $route['started_at'],
            'stops'           => array_map(function ($s) {
                return ['stop_number' => (int) $s['stop_number']] + self::orderSummary($s);
            }, $stops),
            // the map: pickups first, then the drop-offs in stop order
            'waypoints'       => self::waypoints($stops),
        ];
    }

    /** The courier leaves with the route. */
    public static function start(int $courierId): array
    {
        $dao = new RouteDAO();
        $route = $dao->findActiveRoute($courierId);
        if ($route === null) {
            throw new RouteValidationException('You have no route to start.', 404);
        }
        if ($route['status'] !== 'planned') {
            throw new RouteValidationException('This route has already started.');
        }
        $dao->begin();
        try {
            $dao->startRoute((int) $route['id']);
            $dao->commit();
        } catch (Throwable $e) {
            $dao->rollBack();
            throw $e;
        }
        return self::activeRoute($courierId);
    }

    /* ---------- helpers ---------- */

    /**
     * Delivery order: start at the first pickup and always go to the
     * nearest drop-off still to do (nearest neighbour, straight line).
     */
    private static function deliveryOrder(array $orders): array
    {
        $lat = (float) $orders[0]['origin_lat'];
        $lng = (float) $orders[0]['origin_lng'];
        $result = [];
        while ($orders) {
            $best = null;
            $bestKm = INF;
            foreach ($orders as $i => $o) {
                $km = GeoService::haversineKm($lat, $lng, (float) $o['dest_lat'], (float) $o['dest_lng']);
                if ($km < $bestKm) {
                    $best = $i;
                    $bestKm = $km;
                }
            }
            $result[] = $orders[$best];
            $lat = (float) $orders[$best]['dest_lat'];
            $lng = (float) $orders[$best]['dest_lng'];
            unset($orders[$best]);
        }
        return $result;
    }

    /** Points of the trip: every pickup (without repeating a place), then every drop-off. */
    private static function waypoints(array $orders): array
    {
        $points = [];
        $seen = [];
        foreach ($orders as $o) {
            $key = $o['origin_lat'] . ',' . $o['origin_lng'];
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $points[] = ['lat' => (float) $o['origin_lat'], 'lng' => (float) $o['origin_lng'],
                             'kind' => 'pickup', 'name' => $o['origin_name'], 'order_id' => (int) $o['id']];
            }
        }
        foreach ($orders as $o) {
            $points[] = ['lat' => (float) $o['dest_lat'], 'lng' => (float) $o['dest_lng'],
                         'kind' => 'dropoff', 'name' => $o['dest_name'], 'order_id' => (int) $o['id']];
        }
        return $points;
    }

    private static function orderSummary(array $o): array
    {
        return [
            'id'          => (int) $o['id'],
            'status'      => $o['status'],
            'mine'        => $o['courier_id'] !== null,      // already accepted by this courier
            'origin'      => ['name' => $o['origin_name'], 'lat' => (float) $o['origin_lat'], 'lng' => (float) $o['origin_lng']],
            'destination' => ['name' => $o['dest_name'], 'lat' => (float) $o['dest_lat'], 'lng' => (float) $o['dest_lng']],
            'distance_km' => (float) $o['distance_km'],
            'weight_kg'   => (float) $o['weight_kg'],
            'volume_m3'   => (float) $o['volume_m3'],
            'price_total' => (float) $o['price_total'],
            'paid_at'     => $o['paid_at'],
            'items'       => (int) $o['items'],             // number of products (sum of the quantities)
            'client'      => $o['client_name'],
            'attempts'    => (int) $o['attempts'],          // failed delivery attempts so far (0, 1)
        ];
    }

    private static function vehicleSummary(array $v): array
    {
        $today = date('Y-m-d');
        return [
            'id'              => (int) $v['id'],
            'license_plate'   => $v['license_plate'],
            'type'            => $v['type_name'],
            'limit_weight_kg' => (float) $v['limit_weight_kg'],
            'limit_vol_m3'    => (float) $v['limit_vol_m3'],
            'usable'          => $v['status'] === 'approved'
                                 && $v['insurance_expiry_date'] >= $today && $v['inspection_expiry_date'] >= $today,
        ];
    }

    /** 4.50 → "4.5", 0.1000 → "0.1" */
    private static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }
}
