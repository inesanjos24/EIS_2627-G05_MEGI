<?php
/**
 * api/alerts.php — the signed-in user's alerts (staff, couriers, clients, admin)
 *
 *   GET  ?limit=50[&kind=documents|orders][&unread=1]
 *        → {"data": {items: [alert …], total: n, unread: n}}
 *        alert: id, type, kind, level (red|amber|blue), badge, title, detail, text, is_read,
 *               created_at, document, new_documents, expiry_date, days_left,
 *               vehicle {id, plate, type, status, courier}, order_id
 *        most urgent first; only alerts that still apply (total = how many)
 *        kind=orders&unread=1: the client's new "Order accepted" notices (js/dispatch.js)
 *   GET  ?count=1[&kind=…] → {"data": {unread: n}}          pill of the top bar
 *   PUT  {id}              → {"data": {changed, unread}}    marks one alert as read
 *                            (the staff pages do it when the alert's button is used)
 *   PUT  {all: true}       → {"data": {changed, unread}}    marks every alert as read
 *
 * Routing only: the rules are in AlertService, the SQL in AlertDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/AlertService.php';

$user = Auth::requireLogin();

try {
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $kind = isset($_GET['kind']) && $_GET['kind'] !== '' ? (string) $_GET['kind'] : null;
            if (!empty($_GET['count'])) {
                Response::json(['unread' => AlertService::unread($user, $kind)], 200);
            }
            $limit = filter_var($_GET['limit'] ?? AlertService::LIST_LIMIT, FILTER_VALIDATE_INT,
                ['options' => ['default' => AlertService::LIST_LIMIT]]);
            Response::json(AlertService::forUser($user, $limit, $kind, !empty($_GET['unread'])), 200);
            break;

        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            if (!empty($input['all'])) {
                Response::json(AlertService::markRead($user, null), 200);
            }
            $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                Response::error('Send the id of the alert, or all: true.', 422);
            }
            Response::json(AlertService::markRead($user, $id), 200);
            break;

        default:
            header('Allow: GET, PUT');
            Response::error('Method not allowed.', 405);
    }
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/alerts.php: ' . $e->getMessage());
    Response::error('Could not load the alerts. Try again later.', 500);
}
