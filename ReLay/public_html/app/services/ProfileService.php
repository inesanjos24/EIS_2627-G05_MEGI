<?php
require_once __DIR__ . '/../dal/UserDAO.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/UploadService.php';

/**
 * Some fields are wrong (HTTP 422). getErrors(): field name → message,
 * with the same names as the inputs of the forms.
 */
class FieldErrorsException extends InvalidArgumentException
{
    private array $errors;

    public function __construct(array $errors)
    {
        parent::__construct((string) reset($errors));
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

/**
 * ProfileService — the signed-in user's own data (api/profile.php),
 * used by the four profile pages (client, courier, staff, admin).
 *
 *   get()          personal data (+ the courier's documents)
 *   update()       name, username, email, phone, NIF and, optionally, the password
 *   changePhoto()  new photo (uploads/photos/)
 *   addDocument()  courier: new ID card / passport / driving licence, pending
 *                  until staff reviews it (the approved one stays valid meanwhile)
 *
 * The field rules (checkPersonal, checkPassword, checkDocument) are
 * also used by the register form (AuthService).
 */
class ProfileService
{
    public const PASSWORD_MIN = 8;
    public const PASSWORD_MAX = 72;          // bcrypt only uses the first 72 bytes

    /**
     * A document is "expiring" when it ends within this many days
     * (Figma: "Expiring (≤ 3 days)"; forum answer of 07/10: "e.g. 3 days").
     */
    public const EXPIRING_DAYS = 3;

    public const DOC_TYPES = ['citizen_card', 'passport', 'driving_licence'];
    public const DOC_LABELS = [
        'citizen_card'    => 'Citizen card',
        'passport'        => 'Passport',
        'driving_licence' => 'Driving licence',
    ];

    private UserDAO $dao;

    public function __construct(?UserDAO $dao = null)
    {
        $this->dao = $dao ?? new UserDAO();
    }

    /** Profile of the signed-in user. */
    public function get(array $me): array
    {
        $user = $this->dao->find((int) $me['id']);
        if ($user === null) {
            throw new OutOfBoundsException('Account not found.');
        }
        $data = $user->toArray();
        if ($user->role === 'courier') {
            $data['documents'] = self::documentsSummary($this->dao->findDocuments($user->id),
                'api/profile.php?document=', $user->name);
        }
        return $data;
    }

    /**
     * Saves the personal data. The password only changes when one of the
     * three password fields is filled in; then the current one is checked.
     *
     * @throws FieldErrorsException 422 with the wrong fields
     */
    public function update(array $me, array $input): array
    {
        $errors = [];
        $fields = self::checkPersonal($input, $errors);

        $newHash = null;
        $current = (string) ($input['current_password'] ?? '');
        $new = (string) ($input['new_password'] ?? '');
        $confirm = (string) ($input['confirm_password'] ?? '');
        if ($current !== '' || $new !== '' || $confirm !== '') {
            $hash = $this->dao->findPasswordHash((int) $me['id']);
            if ($current === '') {
                $errors['current_password'] = 'Enter your current password to change it.';
            } elseif ($hash === null || !password_verify($current, $hash)) {
                $errors['current_password'] = 'The current password is not correct.';
            }
            self::checkPassword($new, $confirm, $errors, 'new_password', 'confirm_password');
            if (!isset($errors['new_password']) && $new === $current) {
                $errors['new_password'] = 'Choose a password different from the current one.';
            }
            if (!$errors) {
                $newHash = password_hash($new, PASSWORD_DEFAULT);
            }
        }

        if (!$errors) {
            foreach ($this->dao->taken($fields['email'], $fields['username'], $fields['nif'], (int) $me['id']) as $field => $yes) {
                $errors[$field] = self::takenMessage($field);
            }
        }
        if ($errors) {
            throw new FieldErrorsException($errors);
        }

        try {
            $this->dao->updateProfile((int) $me['id'], $fields, $newHash, $me['role'] === 'admin');
        } catch (PDOException $e) {
            throw self::duplicate($e) ?? $e;
        }
        $_SESSION['user']['name'] = $fields['name'];
        return $this->get($me);
    }

    /** New profile photo (JPG, PNG or WebP, max 2 MB). */
    public function changePhoto(array $me, ?array $file): array
    {
        try {
            $path = UploadService::store($file, 'photos', UploadService::PHOTO_TYPES,
                UploadService::MAX_PHOTO_BYTES, 'u' . (int) $me['id']);
        } catch (UploadException $e) {
            throw new FieldErrorsException(['photo' => $e->getMessage()]);
        }
        $old = $this->dao->updatePhoto((int) $me['id'], $path);
        UploadService::delete($old);
        return $this->get($me);
    }

    /**
     * Courier: sends a new ID document or driving licence. It stays
     * 'pending' until staff reviews it; the approved one stays in force.
     */
    public function addDocument(array $me, array $input, ?array $file): array
    {
        if ($me['role'] !== 'courier') {
            throw new DomainException('Only couriers send identity documents and driving licences.');
        }
        $errors = [];
        $doc = self::checkDocument(
            (string) ($input['doc_type'] ?? ''), (string) ($input['doc_number'] ?? ''),
            (string) ($input['expiry_date'] ?? ''), $errors, 'doc_type', 'doc_number', 'expiry_date'
        );
        if ($errors) {
            throw new FieldErrorsException($errors);
        }
        try {
            $path = UploadService::store($file, 'courier-documents', UploadService::DOCUMENT_TYPES,
                UploadService::MAX_DOCUMENT_BYTES, 'c' . (int) $me['id'] . '_' . $doc['doc_type'], true);
        } catch (UploadException $e) {
            throw new FieldErrorsException(['file' => $e->getMessage()]);
        }
        try {
            $this->dao->addDocument((int) $me['id'], $doc['doc_type'], $doc['doc_number'], $doc['expiry_date'], $path);
        } catch (Throwable $e) {
            UploadService::delete($path);
            throw $e;
        }
        return $this->get($me);
    }

    /** Sends one of the courier's own documents (404 when it is not his). */
    public function sendDocument(array $me, int $docId): void
    {
        $doc = $this->dao->findDocument($docId);
        if ($doc === null || (int) $doc['courier_id'] !== (int) $me['id']) {
            throw new OutOfBoundsException('Document not found.');
        }
        $user = $this->dao->find((int) $me['id']);
        // send() adds the extension: "cc_joao_silva" → cc_joao_silva.pdf
        UploadService::send($doc['doc_file'], pathinfo(
            self::documentFileName($doc['doc_type'], $user ? $user->name : '', $doc['doc_file']), PATHINFO_FILENAME));
    }

    /* =================== rules shared with the register form =================== */

    /**
     * Name, username, email, phone and NIF: checks them and returns them
     * cleaned (lower-case email and username, NIF with digits only).
     * The messages go to $errors under the name of each input.
     */
    public static function checkPersonal(array $input, array &$errors): array
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) ($input['name'] ?? '')));
        $username = strtolower(trim((string) ($input['username'] ?? '')));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $phone = preg_replace('/\s+/', ' ', trim((string) ($input['phone'] ?? '')));
        $nif = preg_replace('/\s+/', '', (string) ($input['nif'] ?? ''));

        if ($name === '') {
            $errors['name'] = 'Required field — please fill it in.';
        } elseif (mb_strlen($name) < 3 || mb_strlen($name) > 100 || !preg_match("/^[\\p{L}][\\p{L} '.-]*$/u", $name)) {
            $errors['name'] = 'Write your full name (3 to 100 letters).';
        }
        if ($username === '') {
            $errors['username'] = 'Required field — please fill it in.';
        } elseif (!preg_match('/^[a-z0-9._]{3,20}$/', $username)) {
            $errors['username'] = 'Use 3–20 characters: letters, numbers, dots or underscores.';
        }
        if ($email === '') {
            $errors['email'] = 'Required field — please fill it in.';
        } elseif (strlen($email) > 120 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Invalid email format — e.g. name@domain.com.';
        }
        if ($phone === '') {
            $errors['phone'] = 'Required field — please fill it in.';
        } elseif (strlen($phone) > 20 || !preg_match('/^\+?[0-9]{9,15}$/', str_replace(' ', '', $phone))) {
            $errors['phone'] = 'Enter a valid phone number — e.g. +351 912 345 678.';
        }
        if ($nif === '') {
            $errors['nif'] = 'Required field — please fill it in.';
        } elseif (!preg_match('/^[0-9]{9}$/', $nif)) {
            $errors['nif'] = 'NIF must have 9 digits.';
        }

        return ['name' => $name, 'username' => $username, 'email' => $email, 'phone' => $phone, 'nif' => $nif];
    }

    /** Password rules: 8 to 72 characters with at least one number, typed twice. */
    public static function checkPassword(string $password, string $confirm, array &$errors,
                                         string $field = 'password', string $confirmField = 'password2'): void
    {
        if ($password === '') {
            $errors[$field] = 'Enter the new password.';
        } elseif (strlen($password) < self::PASSWORD_MIN) {
            $errors[$field] = 'Must have at least ' . self::PASSWORD_MIN . ' characters.';
        } elseif (strlen($password) > self::PASSWORD_MAX) {
            $errors[$field] = 'Use at most ' . self::PASSWORD_MAX . ' characters.';
        } elseif (!preg_match('/[0-9]/', $password)) {
            $errors[$field] = 'The password needs at least one number.';
        }
        if ($confirm === '') {
            $errors[$confirmField] = 'Confirm the password.';
        } elseif ($confirm !== $password) {
            $errors[$confirmField] = "Passwords don't match.";
        }
    }

    /**
     * One courier document: type, number and an expiry date after today.
     * @return array doc_type, doc_number, expiry_date (Y-m-d)
     */
    public static function checkDocument(string $type, string $number, string $expiry, array &$errors,
                                         string $typeField, string $numberField, string $expiryField): array
    {
        $number = strtoupper(preg_replace('/\s+/', ' ', trim($number)));
        if (!in_array($type, self::DOC_TYPES, true)) {
            $errors[$typeField] = 'Choose the type of document.';
        }
        if ($number === '') {
            $errors[$numberField] = 'Required field — please fill it in.';
        } elseif (!preg_match('#^[A-Z0-9][A-Z0-9 ./-]{4,29}$#', $number)) {
            $errors[$numberField] = 'Use 5 to 30 letters, numbers, spaces, dots, dashes or slashes.';
        }
        $date = DateTime::createFromFormat('!Y-m-d', $expiry);
        if ($expiry === '') {
            $errors[$expiryField] = 'Required field — please fill it in.';
        } elseif ($date === false || $date->format('Y-m-d') !== $expiry) {
            $errors[$expiryField] = 'Invalid date.';
        } elseif ($expiry <= date('Y-m-d')) {
            $errors[$expiryField] = 'This document is already expired — the expiry date must be after today.';
        }
        return ['doc_type' => $type, 'doc_number' => $number, 'expiry_date' => $expiry];
    }

    /**
     * The courier's documents as the pages show them: one entry for the
     * identity document (citizen card or passport) and one for the
     * driving licence, each with the one in force and a newer upload
     * still waiting for staff.
     *
     * @param array  $rows    courier_documents rows, newest first
     * @param string $fileUrl where the file is opened (+ id)
     * @param string $owner   the courier's name (for the file names shown, e.g. cc_pedro_lima.pdf)
     */
    public static function documentsSummary(array $rows, string $fileUrl, string $owner = ''): array
    {
        $kinds = [
            'identity' => ['label' => 'Identity document', 'types' => ['citizen_card', 'passport']],
            'licence'  => ['label' => 'Driving licence',   'types' => ['driving_licence']],
        ];
        $out = [];
        foreach ($kinds as $kind => $info) {
            $current = null;
            $pending = null;
            foreach ($rows as $row) {
                if (!in_array($row['doc_type'], $info['types'], true)) {
                    continue;
                }
                if ($row['status'] === 'approved' && $current === null) {
                    $current = $row;
                } elseif ($row['status'] === 'pending' && $pending === null && $current === null) {
                    $pending = $row;   // only a pending upload newer than the approved one counts
                }
            }
            $out[] = [
                'kind'    => $kind,
                'label'   => $info['label'],
                'current' => $current ? self::documentArray($current, $fileUrl, $owner) : null,
                'pending' => $pending ? self::documentArray($pending, $fileUrl, $owner) : null,
            ];
        }
        return $out;
    }

    /** One document row → what the browser gets (with its expiry state). */
    public static function documentArray(array $row, string $fileUrl, string $owner = ''): array
    {
        $state = self::expiryState($row['expiry_date']);
        return [
            'id'           => (int) $row['id'],
            'type'         => $row['doc_type'],
            'type_label'   => self::DOC_LABELS[$row['doc_type']] ?? $row['doc_type'],
            'number'       => $row['doc_number'],
            'expiry_date'  => $row['expiry_date'],
            'state'        => $state['state'],
            'days_left'    => $state['days'],
            'status'       => $row['status'],
            'submitted_at' => str_replace(' ', 'T', (string) $row['submitted_at']),
            'reviewed_at'  => $row['reviewed_at'] !== null ? str_replace(' ', 'T', $row['reviewed_at']) : null,
            'review_note'  => $row['review_note'],
            'file_url'     => $fileUrl . (int) $row['id'],
            'file_name'    => self::documentFileName($row['doc_type'], $owner, $row['doc_file']),
        ];
    }

    /**
     * Name shown for a document file (the stored name is random):
     * cc_pedro_lima.pdf, passport_sara_matos.jpg, licence_joao_silva.pdf.
     */
    public static function documentFileName(string $type, string $owner, string $path): string
    {
        $prefix = ['citizen_card' => 'cc', 'passport' => 'passport', 'driving_licence' => 'licence'][$type] ?? 'document';
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'pdf';
        $slug = self::slug($owner);
        return $prefix . ($slug !== '' ? '_' . $slug : '') . '.' . $ext;
    }

    /** "João Silva" → "joao_silva" (letters and digits only, no accents). */
    public static function slug(string $text): string
    {
        $text = strtr(mb_strtolower(trim($text)), [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e',
            'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ó' => 'o',
            'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        ]);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $text), '_');
    }

    /**
     * 'expired' (before today), 'expiring' (EXPIRING_DAYS days or less
     * left) or 'valid', with the days left.
     */
    public static function expiryState(?string $date): array
    {
        if ($date === null || $date === '') {
            return ['state' => 'missing', 'days' => null];
        }
        $today = new DateTimeImmutable('today');
        $days = (int) $today->diff(new DateTimeImmutable($date))->format('%r%a');
        if ($days < 0) {
            return ['state' => 'expired', 'days' => $days];
        }
        return ['state' => $days <= self::EXPIRING_DAYS ? 'expiring' : 'valid', 'days' => $days];
    }

    /* =================== helpers =================== */

    public static function takenMessage(string $field): string
    {
        $what = ['email' => 'email', 'username' => 'username', 'nif' => 'NIF'][$field] ?? $field;
        return 'This ' . $what . ' is already used by another account.';
    }

    /**
     * A UNIQUE key refused the save (two people saving at the same time):
     * the same 422 as the check before the save.
     */
    public static function duplicate(PDOException $e): ?FieldErrorsException
    {
        if ($e->getCode() !== '23000') {
            return null;
        }
        foreach (['uq_users_email' => 'email', 'uq_users_username' => 'username', 'uq_users_nif' => 'nif'] as $key => $field) {
            if (strpos($e->getMessage(), $key) !== false) {
                return new FieldErrorsException([$field => self::takenMessage($field)]);
            }
        }
        return null;
    }
}
