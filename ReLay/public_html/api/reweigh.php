<?php
/**
 * api/reweigh.php — WP4 re-weighting → Return to Origin
 *
 *   GET  ?order_id=1042
 *        → {"data": state}   courier of the order, its client, staff, admin
 *   POST {action: "submit", order_id, actual_weight_kg}
 *        → {"data": state}   the courier assigned to the order
 *   POST {action: "release", order_id, outcome: "deliver"|"return"}
 *        → {"data": state}   the client of the order (after paying) or an admin
 *
 * state: order_id, status, can_reweigh, declared/actual_weight_kg, rto,
 *        rto_reason, amount_due, rto_outcome, breakdown, payment
 *
 * Routing only: the rules are in ReweightService, the SQL in ReweightDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/ReweightService.php';

$user = Auth::user();
if (!$user) {
    Response::error('Not signed in.', 401);
}

try {
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $orderId = filter_var($_GET['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($orderId === false) {
                Response::error('A valid order_id is required.', 422);
            }
            Response::json(ReweightService::state($orderId, $user), 200);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($orderId === false) {
                Response::error('A valid order_id is required.', 422);
            }
            $action = (string) ($input['action'] ?? '');
            if ($action === 'submit') {
                Response::json(ReweightService::submit($orderId, $input['actual_weight_kg'] ?? null, $user), 200);
            } elseif ($action === 'release') {
                Response::json(ReweightService::release($orderId, (string) ($input['outcome'] ?? ''), $user), 200);
            }
            Response::error('Unknown action. Use submit or release.', 422);
            break;

        default:
            header('Allow: GET, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (ReweightForbiddenException $e) {
    Response::error($e->getMessage(), 403);
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/reweigh.php: ' . $e->getMessage());
    Response::error('Could not save the weight. Try again later.', 500);
}
