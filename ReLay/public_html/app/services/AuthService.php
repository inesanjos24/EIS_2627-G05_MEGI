<?php
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../dal/UserDAO.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/ProfileService.php';
require_once __DIR__ . '/UploadService.php';

/** Wrong email or password (HTTP 401). */
class LoginFailedException extends RuntimeException
{
}

/** The account exists but can't sign in now (HTTP 403): pending staff, rejected, deactivated. */
class LoginRefusedException extends RuntimeException
{
}

/**
 * AuthService — register, login and logout (api/auth.php).
 *
 * Passwords: password_hash() when the account is created (bcrypt, with a
 * random salt inside the hash) and password_verify() at the login. The
 * plain password is never stored nor written to a log.
 *
 * Register: clients are active right away; couriers wait for staff
 * (they send their ID document and driving licence with the form) and
 * staff wait for an administrator.
 */
class AuthService
{
    /** Hash checked when the email doesn't exist, so both cases take the same time. */
    private const DUMMY_HASH = '$2y$10$N.0HwK0ubJr8zHHejvAP9.4RioVxeJ20g1QlDh19D0XsTYCz.oLOi';

    private UserDAO $dao;

    public function __construct(?UserDAO $dao = null)
    {
        $this->dao = $dao ?? new UserDAO();
    }

    /** The signed-in user (or null): header of the public pages, name in the top bar. */
    public function me(): ?array
    {
        $session = Auth::user();
        if ($session === null) {
            return null;
        }
        $user = $this->dao->find($session['id']);
        return $user ? $user->toArray() : null;
    }

    /**
     * @return array{user: array, redirect: string}
     * @throws FieldErrorsException  422 empty fields
     * @throws LoginFailedException  401 wrong email or password
     * @throws LoginRefusedException 403 the account can't sign in
     */
    public function login(string $login, string $password): array
    {
        $login = strtolower(trim($login));
        $errors = [];
        if ($login === '') {
            $errors['email'] = 'Required field — please fill it in.';
        }
        if ($password === '') {
            $errors['password'] = 'Required field — please fill it in.';
        }
        if ($errors) {
            throw new FieldErrorsException($errors);
        }

        $account = $this->dao->findForLogin($login);
        $ok = password_verify($password, $account['password_hash'] ?? self::DUMMY_HASH);
        if ($account === null || !$ok) {
            throw new LoginFailedException('Wrong email or password.');
        }
        if (!User::canSignIn($account['role'], $account['status'])) {
            throw new LoginRefusedException(User::refusedMessage($account['role'], $account['status']));
        }

        // a stronger algorithm/cost in a newer PHP: same password, new hash
        if (password_needs_rehash($account['password_hash'], PASSWORD_DEFAULT)) {
            $this->dao->updatePasswordHash((int) $account['id'], password_hash($password, PASSWORD_DEFAULT));
        }

        Auth::login($account);
        $user = $this->dao->find((int) $account['id']);
        return [
            'user'     => $user->toArray(),
            'redirect' => User::homePage($user->role, $user->status),
        ];
    }

    public function logout(): void
    {
        Auth::logout();
    }

    /**
     * Creates an account from register.html.
     *
     * @param array $input  the form fields ($_POST, or JSON without files)
     * @param array $files  $_FILES: courier → id_file and licence_file
     * @return array{user: array, status: string, message: string, redirect: ?string}
     * @throws FieldErrorsException 422 with every wrong field
     */
    public function register(array $input, array $files): array
    {
        $errors = [];
        $role = (string) ($input['role'] ?? '');
        if (!in_array($role, User::REGISTER_ROLES, true)) {
            $errors['role'] = 'Choose the type of account.';
        }
        $fields = ProfileService::checkPersonal($input, $errors);
        $password = (string) ($input['password'] ?? '');
        ProfileService::checkPassword($password, (string) ($input['password2'] ?? ''), $errors, 'password', 'password2');
        if (!self::accepted($input['terms'] ?? null)) {
            $errors['terms'] = 'Accept the terms to create your account.';
        }

        // Step 3 of the form, only for couriers: ID document and driving licence
        $documents = [];
        if ($role === 'courier') {
            $documents[] = ['field' => 'id_file'] + ProfileService::checkDocument(
                (string) ($input['id_type'] ?? ''), (string) ($input['id_number'] ?? ''),
                (string) ($input['id_expiry'] ?? ''), $errors, 'id_type', 'id_number', 'id_expiry');
            $documents[] = ['field' => 'licence_file'] + ProfileService::checkDocument(
                'driving_licence', (string) ($input['licence_number'] ?? ''),
                (string) ($input['licence_expiry'] ?? ''), $errors, 'licence_type', 'licence_number', 'licence_expiry');
            foreach (['id_file', 'licence_file'] as $field) {
                if (($files[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    $errors[$field] = 'Upload the document before submitting.';
                }
            }
        }

        if (!isset($errors['email']) && !isset($errors['username']) && !isset($errors['nif'])) {
            foreach ($this->dao->taken($fields['email'], $fields['username'], $fields['nif']) as $field => $yes) {
                $errors[$field] = ProfileService::takenMessage($field);
            }
        }
        if ($errors) {
            throw new FieldErrorsException($errors);
        }

        // Files only after every field is right, so wrong forms leave nothing behind
        $saved = [];
        try {
            foreach ($documents as $i => $doc) {
                try {
                    $documents[$i]['doc_file'] = $saved[] = UploadService::store(
                        $files[$doc['field']] ?? null, 'courier-documents', UploadService::DOCUMENT_TYPES,
                        UploadService::MAX_DOCUMENT_BYTES, 'new_' . $doc['doc_type'], true);
                } catch (UploadException $e) {
                    $errors[$doc['field']] = $e->getMessage();
                }
            }
            if ($errors) {
                throw new FieldErrorsException($errors);
            }

            $status = $role === 'client' ? 'active' : 'pending';
            $id = $this->dao->create($fields + [
                'role'          => $role,
                'status'        => $status,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            ], $documents);
        } catch (Throwable $e) {
            foreach ($saved as $path) {
                UploadService::delete($path);
            }
            if ($e instanceof PDOException) {
                throw ProfileService::duplicate($e) ?? $e;
            }
            throw $e;
        }

        $messages = [
            'client'  => 'Account created. You can log in now.',
            'courier' => 'Courier account created with status "Pending". A staff member will check your documents; '
                       . 'meanwhile you can log in to follow your profile.',
            'staff'   => 'Staff account created with status "On hold". An administrator must validate it before you can log in.',
        ];
        return [
            'user'     => $this->dao->find($id)->toArray(),
            'status'   => $status,
            'message'  => $messages[$role],
            // staff can't log in yet: they stay on the page with the message
            'redirect' => $role === 'staff' ? null : 'login.html?registered=' . $role,
        ];
    }

    /** Checkbox values sent by forms and JSON: "on", "1", "true", true. */
    private static function accepted($value): bool
    {
        return $value === true || in_array(strtolower((string) $value), ['on', '1', 'true', 'yes'], true);
    }
}
