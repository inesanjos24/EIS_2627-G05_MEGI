<?php
/**
 * api/payments.php — WP1, payment of orders with MockGateway (client)
 *
 *   GET                              → {"data": {unpaid: [...], paid: [order ids]}}
 *   GET  ?order_id=1045&type=order   → {"data": quote}    lines of the "Confirm and pay" pop-up
 *   GET  ?payment_id=12              → {"data": payment}  asks MockGateway (verify) while pending
 *   POST {action: "start", order_id, type: "order"|"rto_fee", outcome?}
 *        → {"data": {payment_id, payment_url, already_paid}}  the browser goes to payment_url
 *
 * type defaults to "order". Routing only: the rules are in
 * PaymentService, the SQL in PaymentDAO, the HTTP calls in MockGatewayClient.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/PaymentService.php';

function positiveInt($value): ?int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? null : $id;
}

try {
    $user = Auth::user();
    if (!$user) {
        Response::error('Not signed in.', 401);
    }
    $service = new PaymentService();

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            if (isset($_GET['payment_id'])) {
                $paymentId = positiveInt($_GET['payment_id']);
                if ($paymentId === null) {
                    Response::error('A valid payment_id is required.', 422);
                }
                Response::json($service->confirm($paymentId, $user), 200);
            }
            if (isset($_GET['order_id'])) {
                $orderId = positiveInt($_GET['order_id']);
                if ($orderId === null) {
                    Response::error('A valid order_id is required.', 422);
                }
                Response::json($service->quote($orderId, (string) ($_GET['type'] ?? 'order'), $user), 200);
            }
            Response::json($service->clientSummary($user), 200);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            if (($input['action'] ?? '') !== 'start') {
                Response::error('Unknown action. Use start.', 422);
            }
            $orderId = positiveInt($input['order_id'] ?? null);
            if ($orderId === null) {
                Response::error('A valid order_id is required.', 422);
            }
            Response::json($service->start(
                $orderId,
                (string) ($input['type'] ?? 'order'),
                $user,
                (string) ($input['outcome'] ?? 'deliver')
            ), 200);
            break;

        default:
            header('Allow: GET, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (PaymentForbiddenException $e) {
    Response::error($e->getMessage(), 403);
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (GatewayException $e) {
    error_log('api/payments.php: ' . $e->getMessage());
    Response::error('MockGateway did not accept the payment: ' . $e->getMessage(), 502);
} catch (Throwable $e) {
    error_log('api/payments.php: ' . $e->getMessage());
    Response::error('Could not process the payment. Try again later.', 500);
}
