<?php
/**
 * api/admin-stats.php — indicators of the admin pages (admin only)
 *
 *   GET ?view=dashboard&period=7d|30d|year       Operational dashboard
 *   GET ?view=finance&period=month|quarter|year  Finance
 *   → {"data": {...}}  (see StatsService)
 *
 * Routing only: StatsService → StatsDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/StatsService.php';

Auth::requireRole('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    Response::error('Method not allowed.', 405);
}

try {
    $service = new StatsService();
    $view = (string) ($_GET['view'] ?? 'dashboard');
    if ($view === 'dashboard') {
        Response::json($service->dashboard((string) ($_GET['period'] ?? '7d')), 200);
    } elseif ($view === 'finance') {
        Response::json($service->finance((string) ($_GET['period'] ?? 'month')), 200);
    }
    Response::error('Unknown view. Use dashboard or finance.', 422);
} catch (InvalidArgumentException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/admin-stats.php: ' . $e->getMessage());
    Response::error('Could not load the indicators. Try again later.', 500);
}
