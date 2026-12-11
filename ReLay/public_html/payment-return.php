<?php
/**
 * payment-return.php — MockGateway sends the client back here after paying.
 * The query string is not trusted: the payment is verified on the server
 * (PaymentService::confirm) before orders.paid_at is filled.
 */
require_once __DIR__ . '/app/core/Auth.php';
require_once __DIR__ . '/app/services/PaymentService.php';

Auth::start();
$dao = new PaymentDAO();
$payment = null;

// the gateway's id in the URL (its name depends on the template)
foreach (['payment_id', 'id', 'session_id', 'payment_intent', 'reference'] as $key) {
    $value = isset($_GET[$key]) ? trim((string) $_GET[$key]) : '';
    if ($value !== '' && strlen($value) <= 100) {
        $payment = $dao->findByGatewayId($value);
        if ($payment !== null) {
            break;
        }
    }
}
// otherwise, the payment started in this session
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
