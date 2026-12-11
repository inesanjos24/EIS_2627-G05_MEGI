<?php
// Public: the Track order page only needs the order number (no login).

require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/services/OrderService.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        Response::error('Method not allowed.', 405);
    }
    $id = (int) preg_replace('/\D/', '', (string) ($_GET['order'] ?? ''));
    $order = $id > 0 ? (new OrderService())->track($id) : null;
    if ($order === null) {
        Response::error("We couldn't find order #" . $id . '. Check the number and try again.', 404);
    }
    Response::json($order, 200);
} catch (Throwable $e) {
    error_log('api/tracking.php: ' . $e->getMessage());
    Response::error('Could not read the order. Try again later.', 500);
}
