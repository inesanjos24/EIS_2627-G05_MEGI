<?php
/**
 * api/csv.php — Import / Export CSV of the Operational dashboard (admin only)
 *
 *   GET  ?entity=users|staff|couriers|vehicles|orders&from=YYYY-MM-DD&to=YYYY-MM-DD
 *        → {"data": {filename, head, rows, count}}   (the browser writes the .csv)
 *   POST {entity, rows: [{column: value, …}, …]}     (the lines of the file, read by the browser)
 *        → {"data": {imported, total, errors: [{row, message}]}}
 *
 * Routing only: the rules are in CsvService, the SQL in CsvDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/CsvService.php';

Auth::requireRole('admin');
$admin = Auth::user();
$adminId = isset($admin['id']) ? (int) $admin['id'] : null;

try {
    $service = new CsvService();
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            Response::json($service->export(
                (string) ($_GET['entity'] ?? ''),
                isset($_GET['from']) ? (string) $_GET['from'] : null,
                isset($_GET['to']) ? (string) $_GET['to'] : null,
                $adminId
            ), 200);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input) || !isset($input['rows']) || !is_array($input['rows'])) {
                Response::error('Send the entity and the rows of the file.', 422);
            }
            Response::json($service->import((string) ($input['entity'] ?? ''), $input['rows'], $adminId), 200);
            break;

        default:
            header('Allow: GET, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/csv.php: ' . $e->getMessage());
    Response::error('Could not read or save the data. Nothing was imported. Try again later.', 500);
}
