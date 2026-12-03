<?php
/**
 * api/settings.php — pricing rates (Sprint 2, section 5)
 *
 *   GET  → {"data": {fee_base, rate_km, rate_kg, updated_at, updated_by, updated_by_name}}
 *          any signed-in user (clients see the rates in the quote)
 *   PUT  {fee_base, rate_km, rate_kg} → 200 {"data": …} | 422 {"error", "fields"}
 *          admin only
 *
 * Routing only: the rules are in PricingService, the SQL in SettingsDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/PricingService.php';

try {
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            if (!Auth::user()) {
                Response::error('Not signed in.', 401);
            }
            Response::json(PricingService::currentRates()->toArray(), 200);
            break;

        case 'PUT':
            Auth::requireRole('admin');
            $admin = Auth::user();
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            $result = PricingService::updateRates(
                $input,
                isset($admin['id']) ? (int) $admin['id'] : null,
                $admin['name'] ?? null
            );
            if ($result['errors']) {
                http_response_code(422);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode([
                    'error'  => reset($result['errors']),
                    'fields' => $result['errors'],
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            Response::json($result['settings']->toArray(), 200);
            break;

        default:
            header('Allow: GET, PUT');
            Response::error('Method not allowed.', 405);
    }
} catch (Throwable $e) {
    error_log('api/settings.php: ' . $e->getMessage());
    Response::error('Could not load or save the rates. Try again later.', 500);
}
