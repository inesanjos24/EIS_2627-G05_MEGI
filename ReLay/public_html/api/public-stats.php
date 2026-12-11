<?php
/**
 * api/public-stats.php — public numbers of the home page (no login)
 *
 *   GET → {"data": {routes_today, deliveries: {total, week, today, on_time}, on_time_pct,
 *                   active_couriers, vehicles_total, vehicles_by_type: [{type, vehicles, couriers}],
 *                   updated_at}}
 *
 * Only aggregated counts. Routing only: PublicStatsService → PublicStatsDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Database.php';
require_once __DIR__ . '/../app/services/PublicStatsService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    Response::error('Method not allowed.', 405);
}

try {
    Response::json((new PublicStatsService())->get(), 200);
} catch (Throwable $e) {
    error_log('api/public-stats.php: ' . $e->getMessage());
    Response::error('Could not load the numbers. Try again later.', 500);
}
