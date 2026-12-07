<?php
/**
 * payment-return.php — MockGateway sends the client back here after paying
 * (return_url in app/config/config.php and in the Settings tab of the gateway).
 *
 * The query string is NOT trusted: it only says which payment to check.
 * PaymentService::confirm() asks MockGateway (verify) on the server and only
 * a verified success fills orders.paid_at. Then the client goes back to
 * client-orders.html, which shows "Payment confirmed" or "Payment not completed".
 */
require_once __DIR__ . '/app/core/Auth.php';
require_once __DIR__ . '/app/services/PaymentService.php';

Auth::start();
$dao = new PaymentDAO();
$payment = null;

// 1) the gateway's id in the URL (the name depends on the template)
foreach (['payment_id', 'id', 'session_id', 'payment_intent', 'reference'] as $key) {
    $value = isset($_GET[$key]) ? trim((string) $_GET[$key]) : '';
    if ($value !== '' && strlen($value) <= 100) {
        $payment = $dao->findByGatewayId($value);
        if ($payment !== null) {
            break;
        }
    }
}
// 2) otherwise, the payment this browser started (PaymentService::start)
if ($payment === null && !empty($_SESSION[PaymentService::SESSION_KEY])) {
    $payment = $dao->findById((int) $_SESSION[PaymentService::SESSION_KEY]);
}

$target = 'client-orders.html';
if ($payment === null) {
    $target .= '?payment=unknown';
} else {
    try {
        (new PaymentService($dao))->confirm($payment->id);
    } catch (Throwable $e) {
        // still pending in the database; the page asks again with api/payments.php
        error_log('payment-return.php: ' . $e->getMessage());
    }
    unset($_SESSION[PaymentService::SESSION_KEY]);
    $target .= '?payment=' . $payment->id;
}

header('Cache-Control: no-store');
header('Location: ' . $target . '#active', true, 303);
exit;
