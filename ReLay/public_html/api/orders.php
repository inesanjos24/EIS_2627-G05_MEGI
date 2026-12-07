<?php

require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/OrderService.php';

try {
    $client = Auth::requireRole('client');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        Response::error('Method not allowed.', 405);
    }
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        Response::error('The request body must be JSON.', 422);
    }
    Response::json((new OrderService())->create($input, $client), 201);
} catch (OrderValidationException $e) {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage(), 'fields' => $e->getErrors()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('api/orders.php: ' . $e->getMessage());
    Response::error('Could not save the order. Try again later.', 500);
}
