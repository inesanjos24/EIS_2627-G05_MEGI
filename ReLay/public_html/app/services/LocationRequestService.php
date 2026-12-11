<?php
require_once __DIR__ . '/../dal/LocationRequestDAO.php';

/** 409: the order is not in a state where the location can be asked or given. */
class LocationRequestStateException extends RuntimeException
{
}

/**
 * Location requests: the client asks where the courier is (order in progress),
 * the courier answers with his GPS position. The client's Track pop-up and the
 * public Track order page show the last answer.
 */
class LocationRequestService
{
    private LocationRequestDAO $dao;

    public function __construct(?LocationRequestDAO $dao = null)
    {
        $this->dao = $dao ?? new LocationRequestDAO();
    }

    /** Client: the newest request of one of his orders (null if he never asked). */
    public function forClient(array $client, int $orderId): ?array
    {
        $this->clientOrder($client, $orderId);
        $r = $this->dao->latestForOrder($orderId);
        return $r ? self::shape($r) : null;
    }

    /** Client: asks for the location. A request still waiting is reused, not repeated. */
    public function request(array $client, int $orderId): array
    {
        $order = $this->clientOrder($client, $orderId);
        if ($order['status'] !== 'in_progress' || $order['courier_id'] === null) {
            throw new LocationRequestStateException('You can only ask for the location while the order is on its way.');
        }
        $last = $this->dao->latestForOrder($orderId);
        if ($last && $last['answered_at'] === null) {
            return self::shape($last);
        }
        return self::shape($this->dao->get($this->dao->create($orderId, (int) $client['id'])));
    }

    /** Courier: the requests waiting for an answer. */
    public function pendingForCourier(array $courier): array
    {
        return array_map(function (array $r): array {
            return [
                'id'           => (int) $r['id'],
                'order_id'     => (int) $r['order_id'],
                'client'       => $r['client_name'],
                'destination'  => $r['dest_name'],
                'requested_at' => substr($r['requested_at'], 11, 5),
            ];
        }, $this->dao->pendingForCourier((int) $courier['id']));
    }

    /** Courier: answers with his position. */
    public function answer(array $courier, int $requestId, $lat, $lng, $place): array
    {
        $r = $this->dao->find($requestId);
        if ($r === null || (int) $r['courier_id'] !== (int) $courier['id']) {
            throw new OutOfBoundsException('Location request #' . $requestId . ' was not found.');
        }
        if ($r['answered_at'] !== null) {
            throw new LocationRequestStateException('This request was already answered.');
        }
        if ($r['status'] !== 'in_progress') {
            throw new LocationRequestStateException('The order is no longer on its way.');
        }
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            throw new InvalidArgumentException('The GPS position is not valid.');
        }
        $place = trim((string) $place);
        $place = $place === '' ? null : mb_substr($place, 0, 120);

        if (!$this->dao->answer($requestId, (float) $lat, (float) $lng, $place)) {
            throw new LocationRequestStateException('This request was already answered.');
        }
        return self::shape($this->dao->get($requestId));
    }

    private function clientOrder(array $client, int $orderId): array
    {
        $order = $this->dao->findOrder($orderId);
        if ($order === null || (int) $order['client_id'] !== (int) $client['id']) {
            throw new OutOfBoundsException('Order #' . $orderId . ' was not found.');
        }
        return $order;
    }

    private static function shape(array $r): array
    {
        $answered = $r['answered_at'] !== null;
        return [
            'id'           => (int) $r['id'],
            'order_id'     => (int) $r['order_id'],
            'requested_at' => substr($r['requested_at'], 11, 5),
            'answered'     => $answered,
            'location'     => $answered ? [
                'lat'   => (float) $r['courier_lat'],
                'lng'   => (float) $r['courier_lng'],
                'place' => $r['place'],
                'at'    => substr($r['answered_at'], 11, 5),
            ] : null,
        ];
    }
}
