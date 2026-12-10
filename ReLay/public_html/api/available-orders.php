<?php
/**
 * api/available-orders.php
 * orders the courier can put into a route (WP2)
 *
 *   GET → 200 {"data": {"vehicle": {id, license_plate, type, limit_weight_kg,
 *                                   limit_vol_m3, usable} | null,
 *                       "orders": [{id, status, mine, origin, destination,
 *                                   distance_km, weight_kg, volume_m3, …}, …]}}
 *         paid orders without a courier, and the ones he accepted in the dispatch
 *   Errors: 401 not signed in · 403 not a courier
 *
 * Routing only: the rules are in RouteService, the SQL in RouteDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/RouteService.php';

try {
    $courier = Auth::requireRole('courier');

    if (Request::method() !== 'GET') {
        header('Allow: GET');
        Response::error('Method not allowed.', 405);
    }
    Response::json(RouteService::available((int) $courier['id']), 200);
} catch (Throwable $e) {
    error_log('api/available-orders.php: ' . $e->getMessage());
    Response::error('Could not load the available orders. Try again later.', 500);
}
