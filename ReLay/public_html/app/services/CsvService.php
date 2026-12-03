<?php
require_once __DIR__ . '/../dal/CsvDAO.php';
require_once __DIR__ . '/PricingService.php';

/**
 * CsvService — Import / Export CSV of the Operational dashboard
 * (Sprint 2, section 6).
 *
 * Export: the rows of one entity created in a date range; passwords
 *         are never exported.
 * Import: every row is checked; the valid rows are saved together in
 *         one transaction and the others come back with the reason
 *         ("Row 3 — license plate 45-ZZ-11 already exists").
 *
 *   users     → client accounts (active)
 *   staff     → staff accounts, validated by the admin who imports them
 *   couriers  → courier accounts (active)
 *   vehicles  → pending, so staff check the documents (insurance, inspection)
 *   orders    → pending (not paid), priced with the current rates
 */
class CsvService
{
    public const MAX_ROWS = 1000;

    /** Columns each import file must have (the template). */
    public const IMPORT_COLUMNS = [
        'users'    => ['name', 'email', 'phone', 'nif', 'password'],
        'staff'    => ['name', 'email', 'phone', 'nif', 'password'],
        'couriers' => ['name', 'email', 'phone', 'nif', 'password'],
        'vehicles' => ['plate', 'vehicle_type', 'model', 'max_weight_kg', 'max_vol_m3', 'courier_email',
                       'insurance_expiry', 'inspection_expiry'],
        'orders'   => ['client_email', 'origin_lat', 'origin_lng', 'destination_lat', 'destination_lng',
                       'weight_kg', 'volume_m3'],
    ];

    /** Columns of each export file. */
    public const EXPORT_COLUMNS = [
        'users'    => ['name', 'email', 'phone', 'nif', 'status', 'created_at'],
        'staff'    => ['name', 'email', 'phone', 'nif', 'status', 'created_at'],
        'couriers' => ['name', 'email', 'phone', 'nif', 'driver_license', 'status', 'created_at'],
        'vehicles' => ['plate', 'vehicle_type', 'model', 'max_weight_kg', 'max_vol_m3', 'courier_email', 'status',
                       'insurance_expiry', 'inspection_expiry', 'created_at'],
        'orders'   => ['id', 'client_email', 'status', 'origin_lat', 'origin_lng', 'destination_lat', 'destination_lng',
                       'distance_km', 'weight_kg', 'volume_m3', 'price_eur', 'paid_at', 'created_at'],
    ];

    private const ROLES = ['users' => 'client', 'staff' => 'staff', 'couriers' => 'courier'];

    private CsvDAO $dao;

    public function __construct(?CsvDAO $dao = null)
    {
        $this->dao = $dao ?? new CsvDAO();
    }

    /* =================== export =================== */

    /**
     * @param string|null $from 'YYYY-MM-DD' (included) or null
     * @param string|null $to   'YYYY-MM-DD' (included) or null
     * @return array{filename: string, head: string[], rows: array, count: int}
     */
    public function export(string $entity, ?string $from, ?string $to, ?int $adminId = null): array
    {
        self::checkEntity($entity);
        $fromDate = self::date($from, 'start date');
        $toDate = self::date($to, 'end date');
        if ($fromDate && $toDate && $fromDate > $toDate) {
            throw new InvalidArgumentException('The end date must be on or after the start date.');
        }

        $head = self::EXPORT_COLUMNS[$entity];
        $rows = array_map(function (array $r) use ($head) {
            return array_map(function ($column) use ($r) {
                $value = $r[$column] ?? '';
                // dates as in the rest of the API: 2026-11-27T10:00:00
                return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)
                    ? str_replace(' ', 'T', $value) : $value;
            }, $head);
        }, $this->dao->export(
            $entity,
            $fromDate ? $fromDate->format('Y-m-d 00:00:00') : null,
            $toDate ? $toDate->modify('+1 day')->format('Y-m-d 00:00:00') : null
        ));

        $this->dao->logExport($adminId, sprintf('%s • %d rows%s', ucfirst($entity), count($rows),
            $fromDate || $toDate ? ' • ' . ($from ?: '…') . ' to ' . ($to ?: '…') : ''));

        return [
            'filename' => 'relay-' . $entity . '-' . date('Y-m-d') . '.csv',
            'head'     => $head,
            'rows'     => $rows,
            'count'    => count($rows),
        ];
    }

    /* =================== import =================== */

    /**
     * @param array $rows the lines of the file after the header, each one
     *                    column name => value (as read by the browser)
     * @return array{imported: int, total: int, errors: array<array{row: int, message: string}>}
     */
    public function import(string $entity, array $rows, ?int $adminId = null): array
    {
        self::checkEntity($entity);
        if (!$rows) {
            throw new InvalidArgumentException('The file has no data rows.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('The file has more than ' . self::MAX_ROWS . ' rows. Split it in smaller files.');
        }
        $first = array_map('strtolower', array_keys((array) reset($rows)));
        $missing = array_diff(self::IMPORT_COLUMNS[$entity], $first);
        if ($missing) {
            throw new InvalidArgumentException('Missing columns: ' . implode(', ', $missing) . '. Use the template.');
        }

        // every value as a trimmed string, column names in lower case
        $rows = array_map(function ($r) {
            $clean = [];
            foreach ((array) $r as $k => $v) {
                $clean[strtolower(trim((string) $k))] = is_scalar($v) ? trim((string) $v) : '';
            }
            return $clean;
        }, array_values($rows));

        $context = $this->context($entity, $rows, $adminId);
        $valid = [];
        $errors = [];
        foreach ($rows as $i => $r) {
            $check = $entity === 'vehicles' ? 'checkVehicle' : ($entity === 'orders' ? 'checkOrder' : 'checkUser');
            $result = $this->$check($r, $context, $entity);
            if (is_string($result)) {
                $errors[] = ['row' => $i + 2, 'message' => $result];   // row 1 is the header
            } else {
                $valid[] = $result;
            }
        }

        if ($valid) {
            $insert = ['vehicles' => 'insertVehicle', 'orders' => 'insertOrder'][$entity] ?? 'insertUser';
            $this->dao->importAll($valid, function (CsvDAO $dao, array $row) use ($insert) {
                $dao->$insert($row);
            }, $adminId, sprintf('%s • %d imported • %d with errors', ucfirst($entity), count($valid), count($errors)));
        }

        return ['imported' => count($valid), 'total' => count($rows), 'errors' => $errors];
    }

    /** What the checks need from the database, read once for the whole file. */
    private function context(string $entity, array $rows, ?int $adminId): array
    {
        $col = function ($name) use ($rows) {
            return array_values(array_unique(array_filter(array_column($rows, $name), 'strlen')));
        };
        $ctx = ['admin' => $adminId, 'seen' => []];
        if (isset(self::ROLES[$entity])) {
            $ctx['emails'] = $this->dao->existingUserValues('email', $col('email'));
            $ctx['nifs'] = $this->dao->existingUserValues('nif', array_map(function ($n) {
                return preg_replace('/\s+/', '', $n);
            }, $col('nif')));
        } elseif ($entity === 'vehicles') {
            $ctx['plates'] = $this->dao->existingPlates(array_map('strtoupper', $col('plate')));
            $ctx['couriers'] = $this->dao->userIdsByEmail('courier', $col('courier_email'));
            $ctx['types'] = $this->dao->vehicleTypes();
        } else {
            $ctx['clients'] = $this->dao->userIdsByEmail('client', $col('client_email'));
            $ctx['rates'] = PricingService::currentRates();
        }
        return $ctx;
    }

    /** users / staff / couriers. @return array|string the row to insert, or the error */
    private function checkUser(array $r, array &$ctx, string $entity)
    {
        $email = strtolower($r['email']);
        $nif = preg_replace('/\s+/', '', $r['nif']);
        if ($r['name'] === '' || mb_strlen($r['name']) > 100) {
            return 'name is empty or longer than 100 characters';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
            return 'email ' . ($email ?: '(empty)') . ' is not valid';
        }
        if (isset($ctx['emails'][$email]) || isset($ctx['seen']['email'][$email])) {
            return "email $email already exists";
        }
        if (!preg_match('/^\+?[0-9 ]{9,18}$/', $r['phone'])) {
            return 'phone number is not valid';
        }
        if (!preg_match('/^\d{9}$/', $nif)) {
            return 'NIF must have 9 digits';
        }
        if (isset($ctx['nifs'][$nif]) || isset($ctx['seen']['nif'][$nif])) {
            return "NIF $nif already exists";
        }
        if (strlen($r['password']) < 8 || !preg_match('/\d/', $r['password'])) {
            return 'password needs 8+ characters with a number';
        }
        $ctx['seen']['email'][$email] = true;
        $ctx['seen']['nif'][$nif] = true;

        $role = self::ROLES[$entity];
        return [
            'role'           => $role,
            'status'         => 'active',
            'name'           => $r['name'],
            'username'       => $this->username($email, $ctx),
            'email'          => $email,
            'phone'          => $r['phone'],
            'nif'            => $nif,
            'password_hash'  => password_hash($r['password'], PASSWORD_DEFAULT),
            'driver_license' => $role === 'courier' && ($r['driver_license'] ?? '') !== '' ? $r['driver_license'] : null,
            // staff added by the admin count as validated by that admin
            'validated_at'   => $role === 'staff' ? date('Y-m-d H:i:s') : null,
            'validated_by'   => $role === 'staff' ? $ctx['admin'] : null,
        ];
    }

    /** @return array|string */
    private function checkVehicle(array $r, array &$ctx)
    {
        $plate = strtoupper($r['plate']);
        $type = $ctx['types'][strtolower($r['vehicle_type'])] ?? null;
        $kg = PricingService::toNumber($r['max_weight_kg']);
        $m3 = PricingService::toNumber($r['max_vol_m3']);
        if (!preg_match('/^[A-Z0-9]{2}-[A-Z0-9]{2}-[A-Z0-9]{2}$/', $plate)) {
            return 'license plate ' . ($plate ?: '(empty)') . ' is not valid (e.g. 12-AB-34)';
        }
        if (isset($ctx['plates'][$plate]) || isset($ctx['seen']['plate'][$plate])) {
            return "license plate $plate already exists";
        }
        if ($type === null) {
            $names = implode(', ', array_column($ctx['types'], 'name'));
            return 'vehicle type "' . $r['vehicle_type'] . "\" doesn't exist ($names)";
        }
        if ($r['model'] === '' || mb_strlen($r['model']) > 60) {
            return 'model is empty or longer than 60 characters';
        }
        if ($kg === null || $kg <= 0) {
            return 'max weight must be a number greater than 0';
        }
        if ($kg > $type['kg']) {
            return sprintf('max weight %s kg is above the %s limit (%s kg)', self::n($kg), $type['name'], self::n($type['kg']));
        }
        if ($m3 === null || $m3 <= 0) {
            return 'max volume must be a number greater than 0';
        }
        if ($m3 > $type['m3']) {
            return sprintf('max volume %s m³ is above the %s limit (%s m³)', self::n($m3), $type['name'], self::n($type['m3']));
        }
        $courier = $ctx['couriers'][strtolower($r['courier_email'])] ?? null;
        if ($courier === null) {
            return 'courier email not found';
        }
        foreach (['insurance_expiry', 'inspection_expiry'] as $field) {
            if (!self::isDate($r[$field])) {
                return 'expiry dates must be valid dates (YYYY-MM-DD)';
            }
        }
        $ctx['seen']['plate'][$plate] = true;
        return [
            'courier_id' => $courier, 'vehicle_type_id' => $type['id'], 'plate' => $plate, 'model' => $r['model'],
            'max_weight_kg' => round($kg, 2), 'max_vol_m3' => round($m3, 3),
            'insurance_expiry' => $r['insurance_expiry'], 'inspection_expiry' => $r['inspection_expiry'],
        ];
    }

    /** @return array|string */
    private function checkOrder(array $r, array &$ctx)
    {
        $client = $ctx['clients'][strtolower($r['client_email'])] ?? null;
        $lat1 = PricingService::toNumber($r['origin_lat']);
        $lng1 = PricingService::toNumber($r['origin_lng']);
        $lat2 = PricingService::toNumber($r['destination_lat']);
        $lng2 = PricingService::toNumber($r['destination_lng']);
        $kg = PricingService::toNumber($r['weight_kg']);
        $m3 = PricingService::toNumber($r['volume_m3']);
        if ($client === null) {
            return 'client email not found';
        }
        foreach ([$lat1, $lat2] as $lat) {
            if ($lat === null || $lat < -90 || $lat > 90) {
                return 'latitude must be between −90 and 90';
            }
        }
        foreach ([$lng1, $lng2] as $lng) {
            if ($lng === null || $lng < -180 || $lng > 180) {
                return 'longitude must be between −180 and 180';
            }
        }
        if ($kg === null || $kg <= 0 || $m3 === null || $m3 <= 0) {
            return 'weight and volume must be numbers greater than 0';
        }
        if ($kg > 3500) {
            return 'weight is above the heaviest vehicle (3500 kg)';
        }

        $km = self::distanceKm($lat1, $lng1, $lat2, $lng2);
        $quote = PricingService::quote($km, $kg, $m3, $ctx['rates']);
        return [
            'client_id' => $client, 'origin_lat' => $lat1, 'origin_lng' => $lng1,
            'destination_lat' => $lat2, 'destination_lng' => $lng2, 'distance_km' => $quote['distance_km'],
            'weight_kg' => round($kg, 3), 'volume_m3' => round($m3, 4),
            'chargeable_weight_kg' => $quote['chargeable_weight_kg'],
            'fee_base' => $quote['fee_base'], 'rate_km' => $quote['rate_km'], 'rate_kg' => $quote['rate_kg'],
            'price_total' => $quote['total'],
        ];
    }

    /* =================== helpers =================== */

    /**
     * Road distance between two points. GeoService (Inês) when it is
     * there; otherwise the straight line (haversine). The only place that
     * depends on GeoService.
     */
    private static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $geo = __DIR__ . '/GeoService.php';
        if (is_file($geo)) {
            require_once $geo;
            if (class_exists('GeoService') && method_exists('GeoService', 'roadKm')) {
                return (float) GeoService::roadKm($lat1, $lng1, $lat2, $lng2);
            }
        }
        $r = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return round(2 * $r * asin(min(1, sqrt($a))), 2);
    }

    /** joana.reis@relay.pt → joana.reis (or joana.reis2, … when taken) */
    private function username(string $email, array &$ctx): string
    {
        $base = substr(preg_replace('/[^a-z0-9._]/', '', strtolower(strstr($email, '@', true))) ?: 'user', 0, 36);
        for ($n = 1; ; $n++) {
            $candidate = $n === 1 ? $base : $base . $n;
            if (!isset($ctx['seen']['username'][$candidate])
                && !$this->dao->existingUserValues('username', [$candidate])) {
                $ctx['seen']['username'][$candidate] = true;
                return $candidate;
            }
        }
    }

    private static function checkEntity(string $entity): void
    {
        if (!isset(self::IMPORT_COLUMNS[$entity])) {
            throw new InvalidArgumentException('Choose Users, Staff, Couriers, Vehicles or Orders.');
        }
    }

    private static function date(?string $value, string $name): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!self::isDate($value)) {
            throw new InvalidArgumentException("The $name must be a date (YYYY-MM-DD).");
        }
        return new DateTimeImmutable($value);
    }

    private static function isDate(string $value): bool
    {
        return (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }
}
