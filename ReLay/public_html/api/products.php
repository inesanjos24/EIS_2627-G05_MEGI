<?php

require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/ProductService.php';

try {
    $client = Auth::requireRole('client');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        header('Allow: GET');
        Response::error('Method not allowed.', 405);
    }
    Response::json((new ProductService())->listForClient($client), 200);
} catch (Throwable $e) {
    error_log('api/products.php: ' . $e->getMessage());
    Response::error('Could not read the products. Try again later.', 500);
}
