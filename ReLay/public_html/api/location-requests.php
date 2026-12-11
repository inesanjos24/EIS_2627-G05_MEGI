<?php
/**
 * api/location-requests.php — "where is my courier?"
 *
 *   client   GET  ?order=1042        → {"data": request|null}   the newest request of the order
 *   client   POST {order_id}         → 201 {"data": request}     a request still waiting is reused
 *   courier  GET                     → {"data": [{id, order_id, client, destination, requested_at} …]}
 *   courier  PUT  {id, lat, lng, place?} → {"data": request}    the answer (GPS position)
 *
 *   request: id, order_id, requested_at "HH:MM", answered, location {lat, lng, place, at} | null
 *   404 unknown order/request · 409 order not on its way or already answered · 422 bad data
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/LocationRequestService.php';

$user = Auth::requireRole('client', 'courier');
$method = $_SERVER['REQUEST_METHOD'];
$allowed = $user['role'] === 'client' ? ['GET', 'POST'] : ['GET', 'PUT'];

try {
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        Response::error('Method not allowed.', 405);
    }
    $service = new LocationRequestService();

    if ($method === 'GET') {
        if ($user['role'] === 'courier') {
            Response::json($service->pendingForCourier($user), 200);
        }
        $orderId = (int) ($_GET['order'] ?? 0);
        if ($orderId <= 0) {
            Response::error('An order number is required.', 422);
        }
        Response::json($service->forClient($user, $orderId), 200);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        Response::error('The request body must be JSON.', 422);
    }
    if ($method === 'POST') {
        Response::json($service->request($user, (int) ($input['order_id'] ?? 0)), 201);
    }
    Response::json($service->answer($user, (int) ($input['id'] ?? 0), $input['lat'] ?? null,
                                    $input['lng'] ?? null, $input['place'] ?? null), 200);
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (LocationRequestStateException $e) {
    Response::error($e->getMessage(), 409);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/location-requests.php: ' . $e->getMessage());
    Response::error('Could not read or save the location request. Try again later.', 500);
}
