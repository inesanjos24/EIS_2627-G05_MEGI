<?php
/**
 * api/admin-activity.php — history of admin actions (admin only)
 *
 *   GET ?limit=4 → {"data": [{id, action, admin_name, target_name, details, created_at}, …]}
 *                  newest first
 *
 * Routing only: AdminActivityService → AdminActivityDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/AdminActivityService.php';

Auth::requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    Response::error('Method not allowed.', 405);
}

try {
    $limit = filter_var($_GET['limit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['default' => null]]);
    Response::json((new AdminActivityService())->recent($limit), 200);
} catch (Throwable $e) {
    error_log('api/admin-activity.php: ' . $e->getMessage());
    Response::error('Could not load the recent activity. Try again later.', 500);
}
