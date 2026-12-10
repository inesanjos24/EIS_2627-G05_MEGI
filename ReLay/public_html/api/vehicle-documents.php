<?php
/**
 * api/vehicle-documents.php
 * renewed certificate of a vehicle ("Update documents")
 *
 *   POST (multipart/form-data) vehicle_id, doc_type (insurance | inspection),
 *        expiry_date, document_file (PDF, JPG or PNG, up to 5 MB)
 *        → 201 {"data": {id, vehicle_id, doc_type, expiry_date, file, status: "pending"}}
 *          the certificate waits for Staff; the vehicle keeps the old one until then
 *   Errors to include (rever todos): 401 not signed in · 403 not a courier · 404 not his vehicle
 *           422 {"error", "fields"} wrong input (type, size or date)
 *
 * Routing only: the rules are in VehicleService, the SQL in VehicleDAO.
 */
require_once __DIR__ . '/../app/core/Request.php';
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/VehicleService.php';

try {
    $courier = Auth::requireRole('courier');

    if (Request::method() !== 'POST') {
        header('Allow: POST');
        Response::error('Method not allowed.', 405);
    }
    // a form with a file: the fields come in $_POST and the file in $_FILES
    Response::json(VehicleService::updateDocument((int) $courier['id'], $_POST, $_FILES), 201);
} catch (VehicleValidationException $e) {
    Response::error($e->getMessage(), $e->getStatus(), $e->getFields());
} catch (Throwable $e) {
    error_log('api/vehicle-documents.php: ' . $e->getMessage());
    Response::error('Could not save the certificate. Try again later.', 500);
}
