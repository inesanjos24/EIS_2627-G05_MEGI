<?php
require_once __DIR__ . '/../dal/AlertDAO.php';
require_once __DIR__ . '/../models/Alert.php';
require_once __DIR__ . '/ProfileService.php';

/**
 * AlertService — alerts of documents and orders, and when they were read.
 *
 *   refresh()        keeps the alerts in step with today's date. Runs
 *                    when a page asks for alerts, approvals or a dispatch
 *                    proposal, so no cron job is needed:
 *                      - an approved vehicle with an expired document is blocked;
 *                      - expired / expiring (≤ 3 days) documents → alert to
 *                        staff and to the vehicle's courier;
 *                      - new certificates of a vehicle in use → one alert to staff.
 *   forUser()        the alerts of the signed-in user that still apply,
 *                    with how many there are and how many are unread
 *   markRead()       one alert, or all, read (alert_recipients.read_at).
 *                    The staff pages mark an alert read when its button is used.
 *   notifyCourier()  staff "Notify courier": the courier gets the alert again as unread
 *   notifyOrder()    order alerts for the other areas (e.g. delivery_failed)
 */
class AlertService
{
    /** "Expiring (≤ 3 days)" of the Vehicle management page (same rule as the documents of the profiles). */
    public const EXPIRING_DAYS = ProfileService::EXPIRING_DAYS;
    public const LIST_LIMIT = 50;

    private const DOC_NAMES = ['insurance' => 'Insurance', 'inspection' => 'Inspection'];

    private static bool $refreshed = false;

    public static function refresh(): void
    {
        if (self::$refreshed) {
            return;
        }
        self::$refreshed = true;

        $dao = new AlertDAO();
        if (!$dao->lock()) {
            return;   // another request is refreshing right now
        }
        try {
            $dao->blockExpiredVehicles();
            $staff = $dao->activeStaffIds();

            foreach ($dao->documentsWithoutAlert('expired', self::EXPIRING_DAYS) as $row) {
                $dao->create($row['doc'] . '_expired', (int) $row['vehicle_id'], null, sprintf(
                    '%s of %s %s (%s) expired on %s. The vehicle is blocked from new routes until staff approves a new certificate.',
                    self::DOC_NAMES[$row['doc']], $row['type'], $row['plate'], $row['courier_name'], self::date($row['expiry_date'])
                ), array_merge($staff, [(int) $row['courier_id']]));
            }

            foreach ($dao->documentsWithoutAlert('expiring', self::EXPIRING_DAYS) as $row) {
                $dao->create($row['doc'] . '_expiring', (int) $row['vehicle_id'], null, sprintf(
                    '%s of %s %s (%s) expires on %s. A new certificate must be uploaded before the deadline.',
                    self::DOC_NAMES[$row['doc']], $row['type'], $row['plate'], $row['courier_name'], self::date($row['expiry_date'])
                ), array_merge($staff, [(int) $row['courier_id']]));
            }

            foreach ($dao->newCertificatesWithoutAlert() as $row) {
                $docs = array_values(array_intersect(array_keys(self::DOC_NAMES), explode(',', $row['docs'])));
                $names = implode(' and ', array_map(function (string $d): string { return strtolower(self::DOC_NAMES[$d]); }, $docs));
                $dao->create('certificate_submitted', (int) $row['vehicle_id'], null, sprintf(
                    'New %s certificate%s of %s %s uploaded on %s by %s. Review it in Vehicles pending approval.',
                    $names, count($docs) > 1 ? 's' : '', $row['type'], $row['plate'],
                    self::date($row['submitted_at'], true), $row['courier_name']
                ), $staff);
            }

            $dao->addStaffToVehicleAlerts(self::EXPIRING_DAYS);
        } finally {
            $dao->unlock();
        }
    }

    /**
     * @param string|null $kind       'documents' (vehicles) | 'orders' | null (all)
     * @param bool        $onlyUnread only the alerts not read yet (client's "Order accepted" notice)
     * @return array{items: array, total: int, unread: int}  total = alerts that still apply
     */
    public static function forUser(array $user, int $limit = self::LIST_LIMIT, ?string $kind = null, bool $onlyUnread = false): array
    {
        self::refresh();
        $dao = new AlertDAO();
        $userId = (int) $user['id'];
        $forCourier = ($user['role'] ?? '') === 'courier';
        $items = array_map(function (array $row) use ($forCourier): array {
            return Alert::fromRow($row)->toArray($forCourier);
        }, $dao->forUser($userId, self::EXPIRING_DAYS, max(1, min(self::LIST_LIMIT, $limit)), $kind, $onlyUnread));

        return [
            'items'  => $items,
            'total'  => $dao->countFor($userId, self::EXPIRING_DAYS, $kind, false),
            'unread' => $dao->unreadCount($userId, self::EXPIRING_DAYS, $kind),
        ];
    }

    /** Number of alerts the user hasn't read (pill of the top bar). */
    public static function unread(array $user, ?string $kind = null): int
    {
        self::refresh();
        return (new AlertDAO())->unreadCount((int) $user['id'], self::EXPIRING_DAYS, $kind);
    }

    /** Number of alerts that still apply, read or not ("Document alerts" card of the staff Profile). */
    public static function total(array $user, ?string $kind = null): int
    {
        self::refresh();
        return (new AlertDAO())->countFor((int) $user['id'], self::EXPIRING_DAYS, $kind, false);
    }

    /**
     * @param int|null $alertId null = all of the user's alerts
     * @return array{changed: int, unread: int}
     */
    public static function markRead(array $user, ?int $alertId): array
    {
        $dao = new AlertDAO();
        $changed = $dao->markRead((int) $user['id'], $alertId);
        return ['changed' => $changed, 'unread' => $dao->unreadCount((int) $user['id'], self::EXPIRING_DAYS)];
    }

    /**
     * "Notify courier" (Vehicle management): the expiring-document alerts
     * of the vehicle go to its courier again, unread. For the staff member
     * who clicked, they are now read (handled).
     *
     * @return int alerts sent
     * @throws DomainException when no document of the vehicle is expiring
     */
    public static function notifyCourier(int $vehicleId, int $courierId, ?int $staffId = null): int
    {
        self::refresh();
        $dao = new AlertDAO();
        $alerts = $dao->liveExpiringOf($vehicleId, self::EXPIRING_DAYS);
        if (!$alerts) {
            throw new DomainException('No document of this vehicle is expiring, so there is nothing to notify.');
        }
        foreach ($alerts as $alert) {
            $dao->addRecipients((int) $alert['id'], [$courierId]);
        }
        if ($staffId !== null) {
            $dao->markVehicleRead($staffId, $vehicleId, ['insurance_expiring', 'inspection_expiring']);
        }
        return count($alerts);
    }

    /**
     * An alert about an order, for the given users (e.g. Inês:
     * delivery_failed to the client). Runs inside the caller's transaction.
     *
     * @param string $type order_accepted | order_rto | delivery_failed
     */
    public static function notifyOrder(int $orderId, string $type, string $message, array $userIds): int
    {
        if (!in_array($type, ['order_accepted', 'order_rto', 'delivery_failed'], true)) {
            throw new InvalidArgumentException('Unknown order alert type.');
        }
        return (new AlertDAO())->create($type, null, $orderId, $message, $userIds);
    }

    /** "2026-12-04" → "04/12/2026" (with the time: "04/12/2026 14:32") */
    private static function date(string $value, bool $withTime = false): string
    {
        $d = new DateTimeImmutable($value);
        return $d->format($withTime ? 'd/m/Y H:i' : 'd/m/Y');
    }
}
