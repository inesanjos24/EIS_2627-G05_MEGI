<?php
/**
 * api/dispatch.php — WP3 dispatch by proximity
 *
 *   GET                 courier → {"data": proposal | null}   asked every 5 s by js/dispatch.js
 *                       proposal: id, order_id, distance_to_pickup_km, seconds_left, expires_at,
 *                                 window_seconds, order {pickup, dropoff, route_km, weight_kg, volume_m3, items}
 *   GET  ?order_id=1044 client of the order, staff, admin
 *                       → {"data": {order_id, state: waiting_payment|searching|offered|assigned|…,
 *                                   courier, proposals (staff and admin only)}}
 *   PUT  {id, action: "accept"|"decline"}   courier → {"data": {status, order_id, vehicle?}}
 *        422 when the 60 s ended or the order was taken meanwhile
 *   POST {order_id}     staff, admin → {"data": proposal | null}   offer the order now
 *                       (the same DispatchService::offer() the payment can call)
 *
 * Every request first expires the proposals older than 60 s and offers
 * the waiting orders again (no cron job). Routing only: the rules are in
 * DispatchService, the SQL in DispatchDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/DispatchService.php';

function orderIdParam($value): ?int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? null : $id;
}

try {
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            if (isset($_GET['order_id'])) {
                $user = Auth::requireRole('client', 'staff', 'admin');
                $orderId = orderIdParam($_GET['order_id']);
                if ($orderId === null) {
                    Response::error('A valid order_id is required.', 422);
                }
                Response::json(DispatchService::orderState($orderId, $user), 200);
            }
            $courier = Auth::requireRole('courier');
            Response::json(DispatchService::pendingFor($courier), 200);
            break;

        case 'PUT':
            $courier = Auth::requireRole('courier');
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            $id = orderIdParam($input['id'] ?? null);
            if ($id === null) {
                Response::error('A valid proposal id is required.', 422);
            }
            Response::json(DispatchService::respond($id, (string) ($input['action'] ?? ''), $courier), 200);
            break;

        case 'POST':
            Auth::requireRole('staff', 'admin');
            $input = json_decode(file_get_contents('php://input'), true);
            $orderId = orderIdParam(is_array($input) ? ($input['order_id'] ?? null) : null);
            if ($orderId === null) {
                Response::error('A valid order_id is required.', 422);
            }
            DispatchService::sweep();
            Response::json(DispatchService::offer($orderId), 200);
            break;

        default:
            header('Allow: GET, PUT, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (DispatchForbiddenException $e) {
    Response::error($e->getMessage(), 403);
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/dispatch.php: ' . $e->getMessage());
    Response::error('Could not load or answer the proposal. Try again later.', 500);
}
