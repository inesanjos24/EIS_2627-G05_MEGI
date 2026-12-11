<?php
/**
 * api/delivery-attempts.php
 * failed delivery attempt of one stop of the running route (at most 2 per order)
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
    $body = Request::body();
    Response::json(DeliveryService::failAttempt((int) $courier['id'], (int) ($body['order_id'] ?? 0),
                                                $body['reason'] ?? null), 201);
} catch (DeliveryValidationException $e) {
    Response::error($e->getMessage(), $e->getStatus(), $e->getFields());
} catch (Throwable $e) {
    error_log('api/delivery-attempts.php: ' . $e->getMessage());
    Response::error('Could not save the failed attempt. Try again later.', 500);
}
