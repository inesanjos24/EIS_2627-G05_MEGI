<?php
/**
 * api/deliveries.php
 * deliveries of the courier: e-POD of a stop (POST) and his Completed orders (GET)
 *
 *   GET                                       → 200 {"data": {kpis, orders}}
 *   GET ?order_id=1038&file=signature|photo   → the e-POD image (only the courier who delivered it)
 *   POST multipart/form-data: order_id, latitude, longitude,
 *        signature_file (PNG from the canvas) and/or photo_file
 *        → 201 {"data": {order_id, status: "completed", route_completed}}
 *
 *   Errors: 401 not signed in · 403 not a courier · 404 not found / not in his route
 *           422 {"error": "...", "fields": {...}} rule not met · 405 other methods
 *
 * Routing only: the rules are in DeliveryService, the SQL in DeliveryDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/DeliveryService.php';

try {
    $courier = Auth::requireRole('courier');
    $courierId = (int) $courier['id'];

    switch (Request::method()) {
        case 'GET':
            $orderId = (int) Request::query('order_id', 0);
            if ($orderId > 0) {
                // sends the image and stops
                DeliveryService::sendProof($courierId, $orderId, (string) Request::query('file', 'signature'));
            }
            Response::json(DeliveryService::history($courierId), 200);
            break;

        case 'POST':
            // a form with files: the fields come in $_POST and the files in $_FILES
            Response::json(DeliveryService::deliver($courierId, $_POST, $_FILES), 201);
            break;

        default:
            header('Allow: GET, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (DeliveryValidationException $e) {
    Response::error($e->getMessage(), $e->getStatus(), $e->getFields());
} catch (Throwable $e) {
    error_log('api/deliveries.php: ' . $e->getMessage());
    Response::error('Could not load or save the deliveries. Try again later.', 500);
}