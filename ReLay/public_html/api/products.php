<?php
/**
 * api/products.php — the signed-in client's products
 *
 *   GET                                                     → {"data": [product …]}
 *   POST   {description, category, weight_kg, volume_m3}    → 201 {"data": product}   new ref P-00N
 *   PUT    {ref, description, category, weight_kg, volume_m3} → {"data": product}     only if no order uses it
 *   DELETE {ref}                                            → {"data": {deleted: ref}} soft delete
 *
 *   product: ref, description, category, weight_kg, volume_m3, created_at, orders (how many use it)
 *   422 {"error", "fields"} · 404 unknown ref · 409 locked by its orders
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/ProductService.php';

$client = Auth::requireRole('client');

try {
    $service = new ProductService();
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        Response::json($service->listForClient($client), 200);
    }
    if (!in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
        header('Allow: GET, POST, PUT, DELETE');
        Response::error('Method not allowed.', 405);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        Response::error('The request body must be JSON.', 422);
    }
    $ref = (string) ($input['ref'] ?? '');

    if ($method === 'POST') {
        Response::json($service->create($client, $input), 201);
    }
    if ($method === 'PUT') {
        Response::json($service->update($client, $ref, $input), 200);
    }
    $service->delete($client, $ref);
    Response::json(['deleted' => $ref], 200);
} catch (ProductValidationException $e) {
    Response::error($e->getMessage(), 422, $e->getErrors());
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (ProductLockedException $e) {
    Response::error($e->getMessage(), 409);
} catch (Throwable $e) {
    error_log('api/products.php: ' . $e->getMessage());
    Response::error('Could not read or save the products. Try again later.', 500);
}
