<?php
require_once __DIR__ . '/../dal/VehicleDAO.php';

/**
 * Wrong input or a rule that is not met. The endpoint answers with
 * $status (422 by default) and, in "fields", which fields are wrong.
 */
class VehicleValidationException extends InvalidArgumentException
{
    private array $fields;
    private int $status;

    public function __construct(string $message, array $fields = [], int $status = 422)
    {
        parent::__construct($message);
        $this->fields = $fields;
        $this->status = $status;
    }

    public function getFields(): array { return $this->fields; }
    public function getStatus(): int   { return $this->status; }
}

/**
 * VehicleService — business rules of the courier's vehicles (BLL).
 *
 *   types()                          vehicle types and their limits
 *   listForCourier($courierId)       his vehicles, with the state of each certificate
 *   register($courierId, $in, $files)        new vehicle → 'pending' for Staff
 *   updateDocument($courierId, $in, $files)  renewed certificate → 'pending' for Staff
 *   activate($courierId, $vehicleId)         the vehicle he is using now
 *
 * Rules: a vehicle can only be used when Staff approved it and its
 * insurance and inspection are valid. Its capacity can't be above the
 * limits of its type. Certificates are PDF, JPG or PNG up to 5 MB.
 */
class VehicleService
{
    public const EXPIRING_DAYS = 3;                       // "expiring" = expires within 3 days
    public const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;      // 5 MB
    public const ALLOWED_FILES = [                        // real type of the file => extension we save
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
    ];
    private const UPLOAD_FOLDER = 'uploads/vehicles/';    // inside public_html

    /** @return array [{id, name, limit_weight_kg, limit_vol_m3}] */
    public static function types(): array
    {
        $types = [];
        foreach (self::dao()->findTypes() as $t) {
            $types[] = [
                'id'              => (int) $t['id'],
                'name'            => $t['name'],
                'limit_weight_kg' => (float) $t['limit_weight_kg'],
                'limit_vol_m3'    => (float) $t['limit_vol_m3'],
            ];
        }
        return $types;
    }

    /** The courier's vehicles, ready for the page. */
    public static function listForCourier(int $courierId): array
    {
        return array_map([self::class, 'toArray'], self::dao()->findByCourier($courierId));
    }

    /**
     * Registers a vehicle (status 'pending') with its two certificates.
     * @param array $in    vehicle_type_id, license_plate, model, max_weight_kg, max_vol_m3,
     *                     insurance_expiry_date, inspection_expiry_date
     * @param array $files $_FILES with insurance_file and inspection_file
     */
    public static function register(int $courierId, array $in, array $files): array
    {
        $dao = self::dao();
        $errors = [];

        // licence plate: Portuguese format AA-00-00 (letters or digits), not used yet
        $plate = strtoupper(trim((string) ($in['license_plate'] ?? '')));
        if (!preg_match('/^[A-Z0-9]{2}-[A-Z0-9]{2}-[A-Z0-9]{2}$/', $plate)) {
            $errors['license_plate'] = 'Use the Portuguese format, e.g. AB-34-CD.';
        } elseif ($dao->plateExists($plate)) {
            $errors['license_plate'] = 'This licence plate is already registered.';
        }

        $model = trim((string) ($in['model'] ?? ''));
        if ($model === '' || mb_strlen($model) > 60) {
            $errors['model'] = 'Write the model (up to 60 characters).';
        }

        // type and capacity: above 0 and not above the limits of the type
        $type = $dao->findType((int) ($in['vehicle_type_id'] ?? 0));
        $kg = self::number($in['max_weight_kg'] ?? null);
        $m3 = self::number($in['max_vol_m3'] ?? null);
        if ($type === null) {
            $errors['vehicle_type_id'] = 'Choose the vehicle type.';
        }
        if ($kg === null || $kg <= 0) {
            $errors['max_weight_kg'] = 'Required field — enter a number greater than 0.';
        } elseif ($type && $kg > (float) $type['limit_weight_kg']) {
            $errors['max_weight_kg'] = 'A ' . $type['name'] . ' carries at most ' . (float) $type['limit_weight_kg'] . ' kg.';
        }
        if ($m3 === null || $m3 <= 0) {
            $errors['max_vol_m3'] = 'Required field — enter a number greater than 0.';
        } elseif ($type && $m3 > (float) $type['limit_vol_m3']) {
            $errors['max_vol_m3'] = 'A ' . $type['name'] . ' carries at most ' . (float) $type['limit_vol_m3'] . ' m³.';
        }

        // certificates: a future expiry date and a valid file
        $insuranceDate = self::futureDate($in['insurance_expiry_date'] ?? null);
        $inspectionDate = self::futureDate($in['inspection_expiry_date'] ?? null);
        if ($insuranceDate === null) {
            $errors['insurance_expiry_date'] = 'Enter a date after today.';
        }
        if ($inspectionDate === null) {
            $errors['inspection_expiry_date'] = 'Enter a date after today.';
        }
        $fileError = self::checkFile($files['insurance_file'] ?? null);
        if ($fileError) {
            $errors['insurance_file'] = $fileError;
        }
        $fileError = self::checkFile($files['inspection_file'] ?? null);
        if ($fileError) {
            $errors['inspection_file'] = $fileError;
        }

        if ($errors) {
            throw new VehicleValidationException('Check the highlighted fields.', $errors);
        }

        // save the files, then the three rows in one transaction
        $docs = [
            'insurance'  => self::saveFile($files['insurance_file']),
            'inspection' => self::saveFile($files['inspection_file']),
        ];
        try {
            $id = $dao->createWithDocuments([
                'courier_id'             => $courierId,
                'vehicle_type_id'        => (int) $type['id'],
                'license_plate'          => $plate,
                'model'                  => $model,
                'max_weight_kg'          => $kg,
                'max_vol_m3'             => $m3,
                'insurance_expiry_date'  => $insuranceDate,
                'inspection_expiry_date' => $inspectionDate,
            ], $docs);
        } catch (Throwable $e) {
            self::deleteFiles($docs);        // nothing saved in the database: remove the files too
            throw $e;
        }
        return self::toArray($dao->findOwned($id, $courierId) + ['pending_documents' => 2]);
    }

    /**
     * Uploads a renewed certificate; it waits for Staff ('pending').
     * @param array $in    vehicle_id, doc_type (insurance | inspection), expiry_date
     * @param array $files $_FILES with document_file
     */
    public static function updateDocument(int $courierId, array $in, array $files): array
    {
        $dao = self::dao();
        $vehicle = $dao->findOwned((int) ($in['vehicle_id'] ?? 0), $courierId);
        if ($vehicle === null) {
            throw new VehicleValidationException('Vehicle not found.', [], 404);
        }

        $errors = [];
        $docType = (string) ($in['doc_type'] ?? '');
        if (!in_array($docType, ['insurance', 'inspection'], true)) {
            $errors['doc_type'] = 'Choose insurance or inspection.';
        }
        $date = self::futureDate($in['expiry_date'] ?? null);
        if ($date === null) {
            $errors['expiry_date'] = 'Enter a date after today.';
        }
        $fileError = self::checkFile($files['document_file'] ?? null);
        if ($fileError) {
            $errors['document_file'] = $fileError;
        }
        if ($errors) {
            throw new VehicleValidationException('Check the highlighted fields.', $errors);
        }

        $file = self::saveFile($files['document_file']);
        try {
            $documentId = $dao->insertDocument((int) $vehicle['id'], $docType, $date, $file);
        } catch (Throwable $e) {
            self::deleteFiles([$file]);
            throw $e;
        }
        return ['id' => $documentId, 'vehicle_id' => (int) $vehicle['id'], 'doc_type' => $docType,
                'expiry_date' => $date, 'file' => $file, 'status' => 'pending'];
    }

    /** Chooses the vehicle the courier is using now. */
    public static function activate(int $courierId, int $vehicleId): array
    {
        $dao = self::dao();
        $vehicle = $dao->findOwned($vehicleId, $courierId);
        if ($vehicle === null) {
            throw new VehicleValidationException('Vehicle not found.', [], 404);
        }
        if (!self::toArray($vehicle + ['pending_documents' => 0])['usable']) {
            throw new VehicleValidationException(
                'Only vehicles approved by Staff with valid insurance and inspection can be used.');
        }
        $dao->setActive($courierId, $vehicleId);
        return self::listForCourier($courierId);
    }

    /* Helpers:*/

    /** A row of the database → what the page shows. */
    private static function toArray(array $v): array
    {
        $insurance = self::state($v['insurance_expiry_date']);
        $inspection = self::state($v['inspection_expiry_date']);
        return [
            'id'                => (int) $v['id'],
            'license_plate'     => $v['license_plate'],
            'model'             => $v['model'],
            'type'              => $v['type_name'],
            'status'            => $v['status'],
            'is_active'         => (bool) $v['is_active'],
            'max_weight_kg'     => (float) $v['max_weight_kg'],
            'max_vol_m3'        => (float) $v['max_vol_m3'],
            'insurance'         => ['expiry_date' => $v['insurance_expiry_date'], 'file' => $v['insurance_doc'], 'state' => $insurance],
            'inspection'        => ['expiry_date' => $v['inspection_expiry_date'], 'file' => $v['inspection_doc'], 'state' => $inspection],
            'pending_documents' => (int) $v['pending_documents'],
            // can take orders: approved by Staff and nothing expired
            'usable'            => $v['status'] === 'approved' && $insurance !== 'expired' && $inspection !== 'expired',
        ];
    }

    /** 'expired' (before today), 'expiring' (within 3 days) or 'valid'. */
    private static function state(string $date): string
    {
        $today = date('Y-m-d');
        if ($date < $today) {
            return 'expired';
        }
        return $date <= date('Y-m-d', strtotime('+' . self::EXPIRING_DAYS . ' days')) ? 'expiring' : 'valid';
    }

    /** "2027-03-15" if it is a real date after today, otherwise null. */
    private static function futureDate($value): ?string
    {
        $d = DateTime::createFromFormat('!Y-m-d', (string) $value);
        if (!$d || $d->format('Y-m-d') !== $value) {
            return null;
        }
        return $value > date('Y-m-d') ? $value : null;
    }

    /** "4,5" or "4.5" → 4.5; anything else → null. */
    private static function number($value): ?float
    {
        $s = str_replace(',', '.', trim((string) $value));
        return is_numeric($s) ? (float) $s : null;
    }

    /** null if the uploaded file is fine, otherwise the message for the page. */
    private static function checkFile(?array $file): ?string
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return 'Upload the certificate (PDF, JPG or PNG).';
        }
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE
            || $file['size'] > self::MAX_UPLOAD_BYTES) {
            return 'The file is too big (maximum 5 MB).';
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            return 'The file could not be uploaded. Try again.';
        }
        // the real type of the file, read from its content (not from its name)
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!isset(self::ALLOWED_FILES[$type])) {
            return 'Only PDF, JPG or PNG files are accepted.';
        }
        return null;
    }

    /** Moves the uploaded file to uploads/vehicles/ with a new random name. @return string web path */
    private static function saveFile(array $file): string
    {
        $folder = __DIR__ . '/../../' . self::UPLOAD_FOLDER;
        if (!is_dir($folder)) {
            mkdir($folder, 0775, true);
        }
        $type = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $name = bin2hex(random_bytes(12)) . '.' . self::ALLOWED_FILES[$type];
        if (!move_uploaded_file($file['tmp_name'], $folder . $name)) {
            throw new RuntimeException('Could not save the uploaded file.');
        }
        return self::UPLOAD_FOLDER . $name;
    }

    private static function deleteFiles(array $paths): void
    {
        foreach ($paths as $path) {
            @unlink(__DIR__ . '/../../' . $path);
        }
    }

    private static function dao(): VehicleDAO
    {
        return new VehicleDAO();
    }
}
