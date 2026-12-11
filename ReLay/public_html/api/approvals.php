<?php
/**
 * api/approvals.php — staff back office (staff and admin)
 *
 *   GET ?view=couriers&status=all|active|inactive&page=1
 *       → {"data": {counts: {pending, documents, active, inactive, without_vehicles},
 *                   pending: [new account …], documents: [updated document …],
 *                   couriers: {items, total, page, pages, page_size, filter}}}
 *   GET ?view=vehicles&status=all|approved|pending|blocked|rejected|disapproved&page=1
 *       → {"data": {counts: {pending, approved, expiring, blocked},
 *                   pending: [vehicle …], vehicles: {items, total, page, pages, page_size, filter}}}
 *   GET ?view=overview   → {"data": {counts, pending_couriers, pending_vehicles}}   staff Profile
 *   GET ?courier=12      → {"data": {courier, documents, vehicles}}   "Courier documents" / "Approved vehicles"
 *   GET ?vehicle=7       → {"data": {vehicle, documents}}            "Vehicle documents"
 *   GET ?document=5      → the file of a courier document (ID card, passport, licence)
 *   PUT {target: "courier",  id, action: approve|reject|deactivate|reactivate, status?, page?}
 *   PUT {target: "document", id, action: approve|reject, status?, page?}   updated document of an active courier
 *   PUT {target: "vehicle",  id, action: approve|reject|disapprove|notify, status?, page?}
 *       → {"data": the page again (same filter and page)} · 404 · 422 {"error"}
 *
 * Routing only: the rules are in ApprovalService, the SQL in ApprovalDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/ApprovalService.php';

$staff = Auth::requireRole('staff', 'admin');

function idParam($value): ?int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? null : $id;
}

try {
    $service = new ApprovalService();

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $filter = (string) ($_GET['status'] ?? 'all');
            $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['default' => 1]]);

            if (isset($_GET['document'])) {
                $id = idParam($_GET['document']);
                if ($id === null) {
                    Response::error('A valid document id is required.', 422);
                }
                $service->sendCourierDocument($id);   // sends the file and stops
            }
            if (isset($_GET['courier'])) {
                $id = idParam($_GET['courier']);
                if ($id === null) {
                    Response::error('A valid courier id is required.', 422);
                }
                Response::json($service->courier($id), 200);
            }
            if (isset($_GET['vehicle'])) {
                $id = idParam($_GET['vehicle']);
                if ($id === null) {
                    Response::error('A valid vehicle id is required.', 422);
                }
                Response::json($service->vehicle($id), 200);
            }

            switch ((string) ($_GET['view'] ?? 'couriers')) {
                case 'couriers':
                    Response::json($service->couriers($filter, $page), 200);
                    break;
                case 'vehicles':
                    Response::json($service->vehicles($filter, $page), 200);
                    break;
                case 'overview':
                    Response::json($service->overview($staff), 200);
                    break;
                default:
                    Response::error('Unknown view. Use couriers, vehicles or overview.', 422);
            }
            break;

        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            $id = idParam($input['id'] ?? null);
            if ($id === null) {
                Response::error('A valid id is required.', 422);
            }
            $action = (string) ($input['action'] ?? '');
            $filter = (string) ($input['status'] ?? 'all');
            $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['default' => 1]]);

            switch ((string) ($input['target'] ?? '')) {
                case 'courier':
                    Response::json($service->courierAction($id, $action, $staff, $filter, $page), 200);
                    break;
                case 'document':
                    Response::json($service->documentAction($id, $action, $staff, $filter, $page), 200);
                    break;
                case 'vehicle':
                    Response::json($service->vehicleAction($id, $action, $staff, $filter, $page), 200);
                    break;
                default:
                    Response::error('target must be courier, document or vehicle.', 422);
            }
            break;

        default:
            header('Allow: GET, PUT');
            Response::error('Method not allowed.', 405);
    }
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/approvals.php: ' . $e->getMessage());
    Response::error('Could not load or change the approvals. Try again later.', 500);
}
