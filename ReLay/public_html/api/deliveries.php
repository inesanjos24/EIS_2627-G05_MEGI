<?php
/**
 * api/deliveries.php
 * proof of delivery (e-POD) of one stop of the running route
 *
 * Routing only: the rules are in DeliveryService, the SQL in DeliveryDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/DeliveryService.php';

try {
    $courier = Auth::requireRole('courier');

    if (Request::method() !== 'POST') {
        header('Allow: POST');
        Response::error('Method not allowed.', 405);
    }
    // a form with files: the fields come in $_POST and the files in $_FILES
    Response::json(DeliveryService::deliver((int) $courier['id'], $_POST, $_FILES), 201);
} catch (DeliveryValidationException $e) {
    Response::error($e->getMessage(), $e->getStatus(), $e->getFields());
} catch (Throwable $e) {
    error_log('api/deliveries.php: ' . $e->getMessage());
    Response::error('Could not save the proof of delivery. Try again later.', 500);
}
