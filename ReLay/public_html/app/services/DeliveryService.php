<?php
require_once __DIR__ . '/../dal/DeliveryDAO.php';
require_once __DIR__ . '/UploadService.php';
require_once __DIR__ . '/AlertService.php';

/**
 * A delivery rule that is not met. The endpoint answers with $status
 * (422 by default), the message and, when there is one, the field.
 */
class DeliveryValidationException extends InvalidArgumentException
{
    private array $fields;
    private int $status;

    public function __construct(string $message, array $fields = [], int $status = 422)
    {
        parent::__construct($message);
        $this->fields = $fields;
        $this->status = $status;
    }

    public function getFields(): ?array { return $this->fields ?: null; }
    public function getStatus(): int    { return $this->status; }
}

/**
 * DeliveryService
 * Closing each stop of the running route (BLL).
 *
 *   deliver($courierId, $data, $files)       e-POD: signature or photo + GPS → order 'completed'
 *   failAttempt($courierId, $orderId, $why)   failed attempt with a reason:
 *                                             1st → back to the available orders (attempt 2)
 *                                             2nd → order 'cancelled'
 *
 * When the last stop is closed, the route becomes 'completed' and the
 * courier can take new orders (single active task rule).
 */
class DeliveryService
{
    public const MAX_ATTEMPTS = 2;

    /** Reasons of a failed attempt (same list as the CHECK of the table). */
    public const REASONS = [
        'client_not_home'   => 'Client not at home',
        'wrong_address'     => 'Wrong address',
        'refused_by_client' => 'Refused by the client',
    ];

    private const FOLDER = 'proofs-of-delivery';   // uploads/proofs-of-delivery/ (private)

    /**
     * e-POD of one stop.
     * @param array $data  $_POST: order_id, latitude, longitude
     * @param array $files $_FILES: signature_file (PNG from the canvas) and/or photo_file
     */
    public static function deliver(int $courierId, array $data, array $files): array
    {
        $orderId = (int) ($data['order_id'] ?? 0);
        $lat = self::coordinate($data['latitude'] ?? null, 90, 'latitude');
        $lng = self::coordinate($data['longitude'] ?? null, 180, 'longitude');

        $hasSignature = ($files['signature_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        $hasPhoto = ($files['photo_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if (!$hasSignature && !$hasPhoto) {
            throw new DeliveryValidationException('Add the client\'s signature or a delivery photo.');
        }

        // 1. the files first (outside the transaction); deleted again if the database fails
        $signature = null;
        $photo = null;
        $field = 'signature_file';                      // the file being checked (for the error)
        try {
            if ($hasSignature) {
                $signature = UploadService::store($files['signature_file'], self::FOLDER, ['png'],
                    UploadService::MAX_DOCUMENT_BYTES, 'sig' . $orderId, true);
            }
            if ($hasPhoto) {
                $field = 'photo_file';
                $photo = UploadService::store($files['photo_file'], self::FOLDER, UploadService::PHOTO_TYPES,
                    UploadService::MAX_DOCUMENT_BYTES, 'photo' . $orderId, true);
            }
        } catch (UploadException $e) {
            UploadService::delete($signature);
            throw new DeliveryValidationException($e->getMessage(), [$field => $e->getMessage()]);
        }

        // 2. order completed + e-POD + maybe the end of the route, all or nothing
        $dao = new DeliveryDAO();
        $dao->begin();
        try {
            $stop = self::lockStop($dao, $orderId, $courierId);
            $dao->insertProof($orderId, $courierId, $signature !== null ? 'signature' : 'photo',
                              $signature, $photo, $lat, $lng);
            $dao->completeOrder($orderId);
            $routeDone = self::closeRouteIfDone($dao, (int) $stop['route_id']);
            $dao->commit();
        } catch (Throwable $e) {
            $dao->rollBack();
            UploadService::delete($signature);
            UploadService::delete($photo);
            throw $e;
        }

        return ['order_id' => $orderId, 'status' => 'completed', 'route_completed' => $routeDone];
    }

    /** A failed delivery attempt (client not at home, wrong address, refused). */
    public static function failAttempt(int $courierId, int $orderId, $reason): array
    {
        $reason = is_string($reason) ? $reason : '';
        if (!isset(self::REASONS[$reason])) {
            throw new DeliveryValidationException('Choose the reason of the failed attempt.',
                ['reason' => 'Choose one of the reasons.']);
        }

        $dao = new DeliveryDAO();
        $dao->begin();
        try {
            $stop = self::lockStop($dao, $orderId, $courierId);
            $attempt = $dao->countAttempts($orderId) + 1;
            $dao->insertAttempt($orderId, (int) $stop['route_id'], $courierId, $attempt, $reason);

            if ($attempt >= self::MAX_ATTEMPTS) {
                $dao->cancelOrder($orderId);
                $status = 'cancelled';
                $message = 'Order #' . $orderId . ': 2nd delivery attempt failed (' . self::REASONS[$reason] .
                           '). The order is cancelled; collect it at a Relay pickup point.';
            } else {
                $dao->releaseOrder($orderId);
                $status = 'pending';
                $message = 'Order #' . $orderId . ': delivery attempt failed (' . self::REASONS[$reason] .
                           '). We will try again (attempt 2 of 2).';
            }
            // the client is warned (Raul's AlertService, inside this transaction)
            AlertService::notifyOrder($orderId, 'delivery_failed', $message, [(int) $stop['client_id']]);

            $routeDone = self::closeRouteIfDone($dao, (int) $stop['route_id']);
            $dao->commit();
        } catch (Throwable $e) {
            $dao->rollBack();
            throw $e;
        }

        return ['order_id' => $orderId, 'status' => $status, 'attempt' => $attempt,
                'max_attempts' => self::MAX_ATTEMPTS, 'route_completed' => $routeDone];
    }

    /** Completed orders page: the 4 KPIs and every closed order with all its data. */
    public static function history(int $courierId): array
    {
        $dao = new DeliveryDAO();
        $rows = $dao->findClosedByCourier($courierId);
        $products = $dao->findClosedProducts($courierId);

        $completed = array_values(array_filter($rows, function ($o) { return $o['status'] === 'completed'; }));
        $cancelled = count($rows) - count($completed);
        $km = array_sum(array_map(function ($o) { return (float) $o['distance_km']; }, $completed));

        $orders = array_map(function ($o) use ($products) {
            $id = (int) $o['id'];
            $items = array_map(function ($p) {
                return [
                    'qty'         => (int) $p['quantity'],
                    'ref'         => $p['ref'],
                    'description' => $p['description'],
                    'category'    => $p['category'],
                    'weight_kg'   => (float) $p['weight_kg'],
                    'volume_m3'   => (float) $p['volume_m3'],
                ];
            }, $products[$id] ?? []);
            return [
                'id'          => $id,
                'status'      => $o['status'],
                'created_at'  => $o['created_at'],
                'closed_at'   => $o['closed_at'],
                'origin'      => ['name' => $o['origin_name'], 'lat' => (float) $o['origin_lat'], 'lng' => (float) $o['origin_lng']],
                'destination' => ['name' => $o['dest_name'], 'lat' => (float) $o['dest_lat'], 'lng' => (float) $o['dest_lng']],
                'distance_km' => (float) $o['distance_km'],
                'weight_kg'   => (float) $o['weight_kg'],
                'volume_m3'   => (float) $o['volume_m3'],
                'client'      => $o['client_name'],
                'vehicle'     => $o['license_plate'] ? $o['vehicle_type'] . ' • ' . $o['license_plate'] : null,
                'products'    => $items,
                // the files are sent by api/deliveries.php?order_id=…&file=… (not public links)
                'epod'        => $o['pod_type'] === null ? null : [
                    'type'          => $o['pod_type'],
                    'submitted_at'  => $o['pod_at'],
                    'has_signature' => $o['signature_file'] !== null,
                    'has_photo'     => $o['photo_file'] !== null,
                ],
            ];
        }, $rows);

        return [
            'kpis' => [
                'completed'      => count($completed),
                'last_completed' => $completed ? $completed[0]['closed_at'] : null,
                'cancelled'      => $cancelled,
                'success_rate'   => $rows ? (int) round(count($completed) / count($rows) * 100) : null,
                'distance_km'    => round($km, 1),
                'average_km'     => $completed ? round($km / count($completed), 1) : 0.0,
                'failed_attempts'=> $dao->countFailedByCourier($courierId),
            ],
            'orders' => $orders,
        ];
    }

    /**
     * Sends the e-POD image of an order the courier delivered, and stops.
     * @param string $file 'signature' or 'photo'
     */
    public static function sendProof(int $courierId, int $orderId, string $file): void
    {
        $proof = (new DeliveryDAO())->findProof($orderId, $courierId);
        $path = $proof === null ? null : ($file === 'photo' ? $proof['photo_file'] : $proof['signature_file']);
        if ($path === null) {
            throw new DeliveryValidationException('This proof of delivery was not found.', [], 404);
        }
        UploadService::send($path, 'epod-' . $orderId . '-' . ($file === 'photo' ? 'photo' : 'signature'));
    }
    /* helpers */

    /** The stop must be in the running route of this courier and still 'in_progress'. */
    private static function lockStop(DeliveryDAO $dao, int $orderId, int $courierId): array
    {
        $stop = $orderId > 0 ? $dao->lockStop($orderId, $courierId) : null;
        if ($stop === null) {
            throw new DeliveryValidationException('Order #' . $orderId . ' is not in your running route.', [], 404);
        }
        if ($stop['status'] !== 'in_progress') {
            throw new DeliveryValidationException('Order #' . $orderId . ' is not being delivered (status: ' .
                                                  $stop['status'] . ').');
        }
        return $stop;
    }

    /** Last stop closed → the route is completed. */
    private static function closeRouteIfDone(DeliveryDAO $dao, int $routeId): bool
    {
        if ($dao->countOpenStops($routeId) > 0) {
            return false;
        }
        $dao->completeRoute($routeId);
        return true;
    }

    /** A number between -$max and $max (latitude 90, longitude 180). */
    private static function coordinate($value, int $max, string $field): float
    {
        $text = str_replace(',', '.', trim((string) $value));
        if ($text === '' || !is_numeric($text) || abs((float) $text) > $max) {
            throw new DeliveryValidationException('The GPS position is missing or wrong.',
                [$field => 'Use a number between -' . $max . ' and ' . $max . '.']);
        }
        return (float) $text;
    }
}