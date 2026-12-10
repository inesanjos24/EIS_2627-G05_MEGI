<?php
/**
 * api/vehicles.php — the courier's vehicles
 *
 *   GET  → 200 {"data": [vehicle, …]}            his vehicles, the active one first
 *   POST (multipart/form-data, from the "Register a new vehicle" form)
 *        vehicle_type_id, license_plate, model, max_weight_kg, max_vol_m3,
 *        insurance_expiry_date, inspection_expiry_date, insurance_file, inspection_file
 *        → 201 {"data": vehicle}                 status 'pending', waiting for Staff
 *   PUT  {"vehicle_id": 2}                       makes it his active vehicle
 *        → 200 {"data": [vehicle, …]}
 *   Errors: 401 not signed in · 403 not a courier · 404 not his vehicle
 *           422 {"error", "fields"} wrong input or rule not met
 *
 * Routing only: the rules are in VehicleService, the SQL in VehicleDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/VehicleService.php';

try {
    $courier = Auth::requireRole('courier');
    $courierId = (int) $courier['id'];

    switch (Request::method()) {
        case 'GET':
            Response::json(VehicleService::listForCourier($courierId), 200);
            break;

        case 'POST':
            // a form with files: the fields come in $_POST and the files in $_FILES
            Response::json(VehicleService::register($courierId, $_POST, $_FILES), 201);
            break;

        case 'PUT':
            $body = Request::body();
            Response::json(VehicleService::activate($courierId, (int) ($body['vehicle_id'] ?? 0)), 200);
            break;

        default:
            header('Allow: GET, POST, PUT');
            Response::error('Method not allowed.', 405);
    }
} catch (VehicleValidationException $e) {
    Response::error($e->getMessage(), $e->getStatus(), $e->getFields());
} catch (Throwable $e) {
    error_log('api/vehicles.php: ' . $e->getMessage());
    Response::error('Could not load or save the vehicles. Try again later.', 500);
}