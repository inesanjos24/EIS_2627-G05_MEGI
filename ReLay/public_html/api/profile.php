<?php
/**
 * api/profile.php — the signed-in user's own profile (client, courier, staff, admin)
 *
 *   GET                     → {"data": profile}   courier: + documents [{kind, label, current, pending}]
 *   GET  ?document=12       → the file of one of my documents (courier)
 *   PUT  {name, username, email, phone, nif,
 *         current_password?, new_password?, confirm_password?}
 *        → {"data": profile} · 422 {"error", "fields"}
 *        the password only changes when one of the three password fields is filled in
 *   POST multipart photo=<file>                          → {"data": profile}  new photo
 *   POST multipart doc_type, doc_number, expiry_date, file → {"data": profile}  courier: new
 *        ID card / passport / driving licence, pending until staff reviews it
 *
 * The field names are the ones of the profile forms (name="…").
 * Routing only: the rules are in ProfileService, the SQL in UserDAO.
 */
require_once __DIR__ . '/../app/core/Response.php';
require_once __DIR__ . '/../app/core/Auth.php';
require_once __DIR__ . '/../app/services/ProfileService.php';

function fieldErrors(FieldErrorsException $e): void
{
    Response::error($e->getMessage(), 422, $e->getErrors());   // {"error", "fields"} (core/Response.php)
}

// any signed-in account, also a courier still pending (he updates his documents here)
$me = Auth::requireLogin();

try {
    $service = new ProfileService();

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            if (isset($_GET['document'])) {
                $docId = filter_var($_GET['document'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($docId === false) {
                    Response::error('A valid document id is required.', 422);
                }
                $service->sendDocument($me, $docId);   // sends the file and stops
            }
            Response::json($service->get($me), 200);
            break;

        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) {
                Response::error('The request body must be JSON.', 422);
            }
            Response::json($service->update($me, $input), 200);
            break;

        case 'POST':
            if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                Response::error('The file is too big to upload. Use files of up to 5 MB.', 422);
            }
            if (isset($_FILES['photo'])) {
                Response::json($service->changePhoto($me, $_FILES['photo']), 200);
            }
            Response::json($service->addDocument($me, $_POST, $_FILES['file'] ?? null), 200);
            break;

        default:
            header('Allow: GET, PUT, POST');
            Response::error('Method not allowed.', 405);
    }
} catch (FieldErrorsException $e) {
    fieldErrors($e);
} catch (OutOfBoundsException $e) {
    Response::error($e->getMessage(), 404);
} catch (InvalidArgumentException | DomainException $e) {
    Response::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('api/profile.php: ' . $e->getMessage());
    Response::error('Could not load or save the profile. Try again later.', 500);
}
