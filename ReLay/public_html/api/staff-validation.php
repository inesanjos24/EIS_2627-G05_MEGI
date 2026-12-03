<?php
/**
 * api/staff-validation.php — Staff management page (admin only)
 *
 *   GET  ?status=all|active|inactive&page=1
 *        → {"data": {pending: [...], staff: {items, total, page, pages, page_size}, counts: {...}}}
 *   POST {id, action: validate|reject|deactivate|reactivate, reason?}
 *        → 200 {"data": {staff, counts}} | 404 | 422 {"error"}
 *
 * Routing only: the rules are in StaffValidationService, the SQL in
 * StaffValidationDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/StaffValidationService.php';

Auth::requireRole('admin');

try {
    $service = new StaffValidationService();

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $filter = isset($_GET['status']) ? (string) $_GET['status'] : 'all';
            $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['default' => 1]]);
            Response::json($service->overview($filter, $page), 200);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                Response::error('A valid staff id is required.', 422);
            }
            $admin = Auth::user();
            $reason = isset($input['reason']) && is_string($input['reason']) ? $input['reason'] : null;
            Response::json($service->apply(
                $id,
                (string) ($input['action'] ?? ''),
                isset($admin['id']) ? (int) $admin['id'] : null,
                $reason
            ), 200);
            break;

        default:
            header('Allow: GET, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/staff-validation.php: ' . $e->getMessage());
    Response::error('Could not load or change the staff accounts. Try again later.', 500);
}
