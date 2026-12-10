<?php
/**
 * api/routes.php
 * the courier's route (WP2 route pooling)
 *
 *
 * route = {id, status, vehicle, total_weight_kg, total_vol_m3, distance_km,
 *          stops: [{stop_number, id, origin, destination, weight_kg, …}],
 *          waypoints: [{lat, lng, kind: pickup|dropoff, name, order_id}]}
 *
 * Routing only: the rules are in RouteService, the SQL in RouteDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/RouteService.php';

try {
    $courier = Auth::requireRole('courier');
    $courierId = (int) $courier['id'];

    switch (Request::method()) {
        case 'GET':
            Response::json(RouteService::activeRoute($courierId), 200);
            break;

        case 'POST':
            $body = Request::body();
            Response::json(RouteService::create($courierId, $body['order_ids'] ?? []), 201);
            break;

        case 'PUT':
            $body = Request::body();
            if (($body['action'] ?? '') !== 'start') {
                Response::error('Unknown action.', 422);
            }
            Response::json(RouteService::start($courierId), 200);
            break;

        default:
            header('Allow: GET, POST, PUT');
            Response::error('Method not allowed.', 405);
    }
} catch (RouteValidationException $e) {
    Response::error($e->getMessage(), $e->getStatus());
} catch (Throwable $e) {
    error_log('api/routes.php: ' . $e->getMessage());
    Response::error('Could not load or save the route. Try again later.', 500);
}
