<?php
/**
 * GeoService: distances between GPS points (km).
 *
 *   GeoService::haversineKm($lat1, $lng1, $lat2, $lng2)  straight line (WP3 dispatch)
 *   GeoService::roadKm($lat1, $lng1, $lat2, $lng2)       by road, OSRM (order price)
 *   GeoService::routeKm([['lat'=>…,'lng'=>…], …])        by road through every stop (WP2 route)
 *
 * The road distance comes from the public OSRM API (the same one map.js
 * draws on the map). If OSRM does not answer, the straight line is used,
 * so an order or a route is never blocked by the internet.
 */
class GeoService
{
    private const OSRM_URL = 'https://router.project-osrm.org/route/v1/driving/';
    private const EARTH_RADIUS_KM = 6371.0;
    private const TIMEOUT_SECONDS = 5;

    /** Straight-line distance on the Earth's surface (Haversine formula). */
    public static function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
           + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        $c = 2 * asin(min(1, sqrt($a)));
        return round(self::EARTH_RADIUS_KM * $c, 2);
    }

    /** Road distance from one point to another. */
    public static function roadKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        return self::routeKm([
            ['lat' => $lat1, 'lng' => $lng1],
            ['lat' => $lat2, 'lng' => $lng2],
        ]);
    }

    /**
     * Road distance through several points, in this order.
     * @param array $points [['lat' => 41.178, 'lng' => -8.598], …]
     */
    public static function routeKm(array $points): float
    {
        if (count($points) < 2) {
            return 0.0;
        }
        $km = self::askOsrm($points);
        if ($km !== null) {
            return $km;
        }
        // OSRM did not answer: sum of the straight lines between the stops
        $total = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $total += self::haversineKm(
                (float) $points[$i - 1]['lat'], (float) $points[$i - 1]['lng'],
                (float) $points[$i]['lat'], (float) $points[$i]['lng']
            );
        }
        return round($total, 2);
    }

    /** Calls OSRM. @return float|null km, or null if it did not answer. */
    private static function askOsrm(array $points): ?float
    {
        // OSRM wants "lng,lat;lng,lat;…" (longitude first)
        $coords = [];
        foreach ($points as $p) {
            $coords[] = sprintf('%F,%F', (float) $p['lng'], (float) $p['lat']);
        }
        $url = self::OSRM_URL . implode(';', $coords) . '?overview=false';

        $context = stream_context_create(['http' => [
            'timeout' => self::TIMEOUT_SECONDS,
            'header'  => "User-Agent: Relay-EIS-FEUP\r\n",
        ]]);
        $json = @file_get_contents($url, false, $context);   // @: no PHP warning if offline
        if ($json === false) {
            return null;
        }
        $data = json_decode($json, true);
        if (($data['code'] ?? '') !== 'Ok' || !isset($data['routes'][0]['distance'])) {
            return null;
        }
        return round($data['routes'][0]['distance'] / 1000, 2);   // OSRM answers in metres
    }
}
