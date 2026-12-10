<?php
/**
 * api/vehicle-types.php 
 * vehicle types and their limits
 *
 *   GET 200 {"data": [{id, name, limit_weight_kg, limit_vol_m3}, …]}
 *         any signed-in user (the courier's "Register a new vehicle" form)
 *
 * Routing only: the rules are in VehicleService, the SQL in VehicleDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/VehicleService.php';

try {
    if (Request::method() !== 'GET') {
        header('Allow: GET');
        Response::error('Method not allowed.', 405);
    }
    if (!Auth::user()) {
        Response::error('Not signed in.', 401);
    }
    Response::json(VehicleService::types(), 200);
} catch (Throwable $e) {
    error_log('api/vehicle-types.php: ' . $e->getMessage());
    Response::error('Could not load the vehicle types. Try again later.', 500);
}
