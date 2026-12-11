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