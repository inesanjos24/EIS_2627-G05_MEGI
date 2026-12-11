<?php
/**
 * api/auth.php — sign in, register and sign out
 *
 *   GET                                     → {"data": user | null}   who is signed in (never 401)
 *   POST {action: "login", email, password} → {"data": {user, redirect}}
 *        401 wrong email or password · 403 account pending (staff), rejected or deactivated
 *   POST {action: "register", role, name, nif, email, phone, username, password, password2, terms,
 *         id_type, id_number, id_expiry, id_file, licence_number, licence_expiry, licence_file}
 *        multipart/form-data (the courier's documents are files) or JSON
 *        → 201 {"data": {user, status, message, redirect}} · 422 {"error", "fields"}
 *   POST {action: "logout"}                 → {"data": null}
 *
 * Routing only: the rules are in AuthService, the SQL in UserDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/AuthService.php';

/** 422 with the message of each wrong field. */
function fieldErrors(FieldErrorsException $e): void
{
    Response::error($e->getMessage(), 422, $e->getErrors());   // {"error", "fields"} (core/Response.php)
}

try {
    $service = new AuthService();

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            Response::json($service->me(), 200);
            break;

        case 'POST':
            // JSON from RelayAPI, or multipart/form-data when there are files
            $isJson = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false;
            $input = $isJson ? json_decode(file_get_contents('php://input'), true) : $_POST;
            if (!$isJson && !$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                // bigger than post_max_size of php.ini: PHP drops the whole form
                Response::error('The files are too big to upload. Use files of up to 5 MB.', 422);
            }
            if (!is_array($input)) {
                Response::error('The request body must be JSON or a form.', 422);
            }

            switch ((string) ($input['action'] ?? '')) {
                case 'login':
                    Response::json($service->login(
                        (string) ($input['email'] ?? $input['login'] ?? ''),
                        (string) ($input['password'] ?? '')
                    ), 200);
                    break;
                case 'register':
                    Response::json($service->register($input, $_FILES), 201);
                    break;
                case 'logout':
                    $service->logout();
                    Response::json(null, 200);
                    break;
                default:
                    Response::error('Unknown action. Use login, register or logout.', 422);
            }
            break;

        default:
            header('Allow: GET, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (FieldErrorsException $e) {
    fieldErrors($e);
} catch (LoginFailedException $e) {
    Response::error($e->getMessage(), 401);
} catch (LoginRefusedException $e) {
    Response::error($e->getMessage(), 403);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/auth.php: ' . $e->getMessage());
    Response::error('Could not complete the request. Try again later.', 500);
}
