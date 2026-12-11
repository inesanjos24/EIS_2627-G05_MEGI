<?php
require_once __DIR__ . '/../dal/DispatchDAO.php';
require_once __DIR__ . '/../models/DispatchProposal.php';
require_once __DIR__ . '/AlertService.php';

/** The proposal is not this courier's (HTTP 403). */
class DispatchForbiddenException extends RuntimeException
{
}

/**
 * DispatchService — WP3, dynamic dispatch queue by proximity.
 *
 * When an order is paid it waits in "Pending" (paid_at filled). offer()
 * picks the courier nearest to the pickup point and gives him 60 s to
 * answer:
 *   - where a courier is = his last drop-off (latest e-POD); without an
 *     e-POD, the destination of his last completed order; without any
 *     delivery, the FEUP (decision of 26/11);
 *   - distance in a straight line (Haversine, GeoService of Inês);
 *   - only active couriers whose vehicle is approved, has insurance and
 *     inspection valid today and carries the order's weight and volume;
 *   - a courier never gets the same order twice (UNIQUE order_id + courier_id)
 *     and has one proposal at a time.
 * Accept → the order is his (Initiated). Decline or 60 s without answer →
 * the next nearest courier. The expiry is checked on every request
 * (sweep(), called when couriers ask for proposals every 5 s), so no
 * cron job is needed.
 */
class DispatchService
{
    public const WINDOW_SECONDS = 60;

    /** Couriers who never delivered start at the FEUP (origin of the seed orders). */
    public const FEUP_LAT = 41.178000;
    public const FEUP_LNG = -8.598000;

    /** At most this many waiting orders are offered per request. */
    private const SWEEP_LIMIT = 20;

    private static bool $swept = false;

    /**
     * Offers a paid order to the nearest free courier. Safe to call many
     * times: an order with an open proposal keeps it. Beatriz's
     * PaymentService can call it right after a payment succeeds; the
     * sweep() does it anyway within 5 s.
     *
     * @return array|null the open proposal (toArray), or null when no courier can take it now
     */
    public static function offer(int $orderId): ?array
    {
        $dao = new DispatchDAO();
        $dao->begin();
        try {
            $order = $dao->lockOrder($orderId);
            if ($order === null || $order['status'] !== 'pending' || $order['paid_at'] === null
                || $order['courier_id'] !== null) {
                $dao->commit();
                return null;   // not paid yet, already assigned or cancelled
            }
            $open = $dao->openProposal($orderId, null);
            if ($open !== null) {
                $dao->commit();
                return $open->toArray();
            }

            $ranked = self::rank($dao->candidates($orderId, (float) $order['declared_weight_kg'], (float) $order['volume_m3']),
                (float) $order['origin_lat'], (float) $order['origin_lng']);
            foreach ($ranked as $candidate) {
                $dao->lockCourier($candidate['courier_id']);
                if ($dao->openProposal(null, $candidate['courier_id']) !== null) {
                    continue;   // got another proposal a moment ago
                }
                $id = $dao->createProposal($orderId, $candidate['courier_id'], $candidate['km'], self::WINDOW_SECONDS);
                $dao->commit();
                return ['id' => $id, 'order_id' => $orderId, 'courier_id' => $candidate['courier_id'],
                        'distance_to_pickup_km' => round($candidate['km'], 2), 'seconds_left' => self::WINDOW_SECONDS];
            }
            $dao->commit();
            return null;   // nobody free now: the next sweep tries again
        } catch (Throwable $e) {
            $dao->rollBack();
            throw $e;
        }
    }

    /** Expires the overdue proposals and offers every paid order still without a courier. */
    public static function sweep(): void
    {
        if (self::$swept) {
            return;
        }
        self::$swept = true;
        AlertService::refresh();   // expired documents block vehicles before choosing couriers

        $dao = new DispatchDAO();
        $dao->expireOverdue();
        foreach ($dao->waitingOrders(self::SWEEP_LIMIT) as $orderId) {
            try {
                self::offer($orderId);
            } catch (Throwable $e) {
                error_log('DispatchService::sweep order ' . $orderId . ': ' . $e->getMessage());
            }
        }
    }

    /** What the courier page asks every 5 s: his open proposal, or null. */
    public static function pendingFor(array $courier): ?array
    {
        self::sweep();
        $proposal = (new DispatchDAO())->openProposalWithOrder((int) $courier['id']);
        return $proposal ? $proposal->toArray() + ['window_seconds' => self::WINDOW_SECONDS] : null;
    }

    /**
     * The courier accepts or declines.
     *
     * @return array{status: string, order_id: int, vehicle?: array}
     * @throws DispatchForbiddenException 403 not his proposal
     * @throws OutOfBoundsException       404 no such proposal
     * @throws DomainException            422 already answered, expired, order taken, no vehicle
     */
    public static function respond(int $proposalId, string $action, array $courier): array
    {
        if (!in_array($action, ['accept', 'decline'], true)) {
            throw new InvalidArgumentException('Unknown action. Use accept or decline.');
        }
        $dao = new DispatchDAO();
        $dao->begin();
        try {
            $proposal = $dao->lockProposal($proposalId);
            if ($proposal === null) {
                throw new OutOfBoundsException('Proposal not found.');
            }
            if ($proposal->courierId !== (int) $courier['id']) {
                throw new DispatchForbiddenException('This proposal was sent to another courier.');
            }
            if ($proposal->status !== 'pending') {
                throw new DomainException('This proposal was already ' . $proposal->status . '.');
            }

            if ($proposal->secondsLeft <= 0) {
                $dao->closeProposal($proposalId, 'expired');
                $dao->commit();
                self::offerNext($proposal->orderId);
                throw new DomainException('The 60 seconds ended, so the order went to another courier.');
            }

            if ($action === 'decline') {
                $dao->closeProposal($proposalId, 'declined');
                $dao->commit();
                self::offerNext($proposal->orderId);
                return ['status' => 'declined', 'order_id' => $proposal->orderId];
            }

            // accept
            $order = $dao->lockOrder($proposal->orderId);
            if ($order === null || $order['status'] !== 'pending' || $order['paid_at'] === null || $order['courier_id'] !== null) {
                $dao->closeProposal($proposalId, 'expired');
                $dao->commit();
                throw new DomainException('This order is no longer available.');
            }
            $vehicle = $dao->vehicleFor((int) $courier['id'], (float) $order['declared_weight_kg'], (float) $order['volume_m3']);
            if ($vehicle === null) {
                throw new DomainException('Your vehicle can no longer take this order (approval, documents or capacity).');
            }
            if (!$dao->assignOrder($proposal->orderId, (int) $courier['id'], (int) $vehicle['id'])) {
                throw new DomainException('This order is no longer available.');
            }
            $dao->closeProposal($proposalId, 'accepted');
            // the client's "Order accepted" notice (Figma): js/dispatch.js shows it on the client pages
            AlertService::notifyOrder($proposal->orderId, 'order_accepted', sprintf(
                '%s accepted order #%d and is on the way to pick it up.',
                $courier['name'], $proposal->orderId
            ), [(int) $order['client_id']]);
            $dao->commit();

            return [
                'status'   => 'accepted',
                'order_id' => $proposal->orderId,
                'vehicle'  => ['id' => (int) $vehicle['id'], 'plate' => $vehicle['license_plate'], 'type' => $vehicle['type']],
            ];
        } catch (Throwable $e) {
            $dao->rollBack();
            throw $e;
        }
    }

    /**
     * Dispatch state of an order. Staff and admin also see every proposal
     * (who was offered it, at what distance, and the answer).
     */
    public static function orderState(int $orderId, array $user): array
    {
        self::sweep();
        $dao = new DispatchDAO();
        $order = $dao->orderSummary($orderId);
        if ($order === null) {
            throw new OutOfBoundsException('Order not found.');
        }
        $isStaff = in_array($user['role'], ['staff', 'admin'], true);
        if (!$isStaff && !($user['role'] === 'client' && (int) $order['client_id'] === (int) $user['id'])) {
            throw new DispatchForbiddenException('You can only follow your own orders.');
        }

        if ($order['courier_id'] !== null) {
            $state = 'assigned';
        } elseif ($order['status'] !== 'pending') {
            $state = $order['status'];
        } elseif ($order['paid_at'] === null) {
            $state = 'waiting_payment';
        } else {
            $state = $dao->openProposal($orderId, null) !== null ? 'offered' : 'searching';
        }
        $out = [
            'order_id' => (int) $order['id'],
            'state'    => $state,
            'courier'  => $order['courier_id'] !== null ? ['id' => (int) $order['courier_id'], 'name' => $order['courier_name']] : null,
        ];
        if ($isStaff) {
            $out['proposals'] = array_map(function (DispatchProposal $p): array {
                return $p->toArray();
            }, $dao->proposalsOf($orderId));
        }
        return $out;
    }

    /** After a decline or an expiry: the order goes to the next nearest courier. */
    private static function offerNext(int $orderId): void
    {
        try {
            self::offer($orderId);
        } catch (Throwable $e) {
            // the answer is saved; the next sweep offers the order again
            error_log('DispatchService::offerNext order ' . $orderId . ': ' . $e->getMessage());
        }
    }

    /** Straight-line distance in km (GeoService::haversineKm of Inês when it is in the project). */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        foreach ([__DIR__ . '/../core/GeoService.php', __DIR__ . '/GeoService.php'] as $file) {
            if (is_file($file)) {
                require_once $file;
                if (class_exists('GeoService') && method_exists('GeoService', 'haversineKm')) {
                    return (float) GeoService::haversineKm($lat1, $lng1, $lat2, $lng2);
                }
            }
        }
        // same formula, while GeoService.php is not in the repository
        $r = 6371.0;   // Earth radius, km
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    /**
     * One row per courier (his best vehicle), with where he is and the
     * distance to the pickup point, nearest first.
     */
    private static function rank(array $rows, float $pickupLat, float $pickupLng): array
    {
        $byCourier = [];
        foreach ($rows as $row) {
            $id = (int) $row['courier_id'];
            if (isset($byCourier[$id])) {
                continue;   // rows come with the vehicle in use first
            }
            if ($row['pod_lat'] !== null) {
                [$lat, $lng, $from] = [(float) $row['pod_lat'], (float) $row['pod_lng'], 'last_epod'];
            } elseif ($row['done_lat'] !== null) {
                [$lat, $lng, $from] = [(float) $row['done_lat'], (float) $row['done_lng'], 'last_delivery'];
            } else {
                [$lat, $lng, $from] = [self::FEUP_LAT, self::FEUP_LNG, 'feup'];
            }
            $byCourier[$id] = [
                'courier_id' => $id,
                'km'         => self::distanceKm($lat, $lng, $pickupLat, $pickupLng),
                'from'       => $from,
            ];
        }
        $list = array_values($byCourier);
        usort($list, function (array $a, array $b): int {
            return $a['km'] <=> $b['km'] ?: $a['courier_id'] <=> $b['courier_id'];
        });
        return $list;
    }
}
