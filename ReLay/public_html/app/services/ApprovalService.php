<?php
require_once __DIR__ . '/../dal/ApprovalDAO.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/ProfileService.php';
require_once __DIR__ . '/AlertService.php';
require_once __DIR__ . '/UploadService.php';

/**
 * ApprovalService — the staff back office (Courier management and
 * Vehicle management, api/approvals.php).
 *
 * Couriers
 *   approve     new account (pending → active), only with an identity
 *               document and a driving licence that are not expired —
 *               checked here, not only by hiding the button.
 *   reject      new account (→ rejected)
 *   deactivate  active → inactive: he can't sign in nor get orders
 *   reactivate  inactive → active
 *
 * Updated documents (a new ID document / licence of an active courier)
 *   approve     the new document replaces the one in force (not if expired)
 *   reject      the new document is refused; the one in force stays
 *
 * Vehicles
 *   approve     new vehicle (needs valid insurance and inspection and an
 *               active courier), or the new certificates of a vehicle in use
 *               (a blocked vehicle with both documents valid again is approved)
 *   reject      new vehicle, or its new certificates
 *   disapprove  a vehicle blocked by an expired document is taken out for good
 *   notify      "Notify courier": the courier gets the expiring alert again
 *
 * Lists: pending requests oldest first; full lists alphabetical, with a
 * status filter and 10 per page (Figma notes, 29/11).
 */
class ApprovalService
{
    public const PAGE_SIZE = 10;

    public const COURIER_FILTERS = [
        'all'      => ['active', 'inactive'],
        'active'   => ['active'],
        'inactive' => ['inactive'],
    ];

    public const VEHICLE_FILTERS = [
        'all'         => ['approved', 'blocked', 'pending', 'rejected', 'disapproved'],
        'approved'    => ['approved'],
        'pending'     => ['pending'],
        'blocked'     => ['blocked'],
        'rejected'    => ['rejected'],
        'disapproved' => ['disapproved'],
    ];

    private const VEHICLE_STATUS = [
        'pending'     => 'Pending',
        'approved'    => 'Approved',
        'blocked'     => 'Blocked',
        'rejected'    => 'Rejected',
        'disapproved' => 'Disapproved',
    ];

    private const DOC_NAMES = ['insurance' => 'Insurance', 'inspection' => 'Inspection'];

    private ApprovalDAO $dao;

    public function __construct(?ApprovalDAO $dao = null)
    {
        $this->dao = $dao ?? new ApprovalDAO();
    }

    /* =================== pages =================== */

    /**
     * Courier management: cards, new accounts waiting for staff, new
     * documents of active couriers, one page of all couriers.
     */
    public function couriers(string $filter = 'all', int $page = 1): array
    {
        AlertService::refresh();   // a vehicle blocked today changes "Without approved vehicles"
        $accounts = $this->pendingAccounts();
        $documents = $this->pendingDocuments();
        $counts = $this->dao->courierCounts();
        return [
            'counts'    => ['pending' => count($accounts), 'documents' => count($documents)] + $counts,
            'pending'   => $accounts,
            'documents' => $documents,
            'couriers'  => $this->couriersPage($filter, $page),
        ];
    }

    /** Vehicle management: cards, vehicles waiting for staff, one page of all vehicles. */
    public function vehicles(string $filter = 'all', int $page = 1): array
    {
        AlertService::refresh();   // blocks vehicles whose document expired today
        return [
            'counts'   => $this->dao->vehicleCounts(AlertService::EXPIRING_DAYS),
            'pending'  => $this->pendingVehicles(),
            'vehicles' => $this->vehiclesPage($filter, $page),
        ];
    }

    /**
     * Staff Profile (overview): 3 cards (Figma), the document alerts and
     * the two pending tables. "Pending couriers" counts the new accounts
     * and the updated documents.
     */
    public function overview(array $staff): array
    {
        AlertService::refresh();
        $accounts = $this->pendingAccounts();
        $documents = $this->pendingDocuments();
        $vehicles = $this->pendingVehicles();
        return [
            'counts' => [
                'pending_couriers'  => count($accounts) + count($documents),
                'pending_accounts'  => count($accounts),
                'pending_documents' => count($documents),
                'pending_vehicles'  => count($vehicles),
                'alerts'            => AlertService::total($staff, 'documents'),
                'unread_alerts'     => AlertService::unread($staff, 'documents'),
            ],
            'pending_couriers' => $accounts,
            'pending_vehicles' => $vehicles,
        ];
    }

    /**
     * "Courier documents" and "Approved vehicles" pop-ups.
     * request: 'account' (new account), 'documents' (new document of an
     * active courier) or null.
     */
    public function courier(int $id): array
    {
        $row = $this->dao->findCourier($id);
        if ($row === null) {
            throw new OutOfBoundsException('Courier not found.');
        }
        $docs = $this->dao->documentsOf([$id])[$id];
        $summary = ProfileService::documentsSummary($docs, 'api/approvals.php?document=', (string) $row['name']);
        $request = null;
        $requestedAt = null;
        if ($row['status'] === 'pending') {
            $request = 'account';
            $requestedAt = $row['created_at'];
        } else {
            foreach ($summary as $kind) {
                if ($kind['pending'] !== null && $row['status'] === 'active') {
                    $request = 'documents';
                    $at = str_replace('T', ' ', $kind['pending']['submitted_at']);
                    $requestedAt = $requestedAt === null || $at > $requestedAt ? $at : $requestedAt;
                }
            }
        }
        return [
            'courier'   => self::courierBasics($row) + [
                'request'      => $request,
                'requested_at' => $requestedAt !== null ? str_replace(' ', 'T', $requestedAt) : null,
            ],
            'documents' => $summary,
            'vehicles'  => array_map([self::class, 'vehicleBasics'], $this->dao->approvedVehiclesOf($id)),
        ];
    }

    /**
     * "Vehicle documents" pop-up: for the insurance and the inspection, the
     * certificate in force and the newest one waiting for staff (if any).
     * request: 'vehicle' (new vehicle), 'documents' (new certificates of a
     * vehicle in use) or null; can_disapprove for a blocked vehicle.
     */
    public function vehicle(int $id): array
    {
        $row = $this->dao->findVehicle($id);
        if ($row === null) {
            throw new OutOfBoundsException('Vehicle not found.');
        }
        $pendingDocs = $this->dao->documentsOfVehicles([$id], true)[$id];
        $isNew = $row['status'] === 'pending';
        $out = [];
        foreach (self::DOC_NAMES as $type => $label) {
            $newest = self::newestOfType($pendingDocs, $type);
            $out[] = [
                'type'    => $type,
                'label'   => $label . ' certificate',
                'current' => $row[$type . '_expiry_date'] === null ? null : [
                    'expiry_date' => $row[$type . '_expiry_date'],
                    'file_url'    => self::fileUrl($row[$type . '_doc']),
                    'file_name'   => self::vehicleFileName($type, (string) $row['license_plate'], $row[$type . '_doc']),
                ] + self::state($row[$type . '_expiry_date']),
                'pending' => $newest === null ? null : [
                    'id'           => (int) $newest['id'],
                    'expiry_date'  => $newest['expiry_date'],
                    'submitted_at' => str_replace(' ', 'T', $newest['submitted_at']),
                    'file_url'     => self::fileUrl($newest['doc_file']),
                    'file_name'    => self::vehicleFileName($type, (string) $row['license_plate'], $newest['doc_file']),
                ] + self::state($newest['expiry_date']),
            ];
        }
        $request = $isNew ? 'vehicle'
                 : (in_array($row['status'], ['approved', 'blocked'], true) && $pendingDocs ? 'documents' : null);
        $problem = $request !== null ? self::vehicleProblem($row, $pendingDocs, $isNew) : null;
        return [
            'vehicle'   => self::vehicleBasics($row) + [
                'request'        => $request,
                'can_approve'    => $request !== null && $problem === null,
                'problem'        => $problem,
                'can_disapprove' => $row['status'] === 'blocked',
            ],
            'documents' => $out,
        ];
    }

    /** Sends the file of a courier document (staff and admin only, checked by the endpoint). */
    public function sendCourierDocument(int $docId): void
    {
        $doc = $this->dao->findCourierDocument($docId);
        if ($doc === null) {
            throw new OutOfBoundsException('Document not found.');
        }
        // send() adds the extension: "cc_joao_silva" → cc_joao_silva.pdf
        UploadService::send($doc['doc_file'], pathinfo(
            ProfileService::documentFileName($doc['doc_type'], (string) $doc['courier_name'], $doc['doc_file']), PATHINFO_FILENAME));
    }

    /* =================== actions =================== */

    /**
     * @return array the Courier management page again (same filter and page)
     * @throws InvalidArgumentException unknown action (422)
     * @throws OutOfBoundsException     no courier with that id (404)
     * @throws DomainException          not allowed now (422), e.g. expired licence
     */
    public function courierAction(int $id, string $action, array $staff, string $filter = 'all', int $page = 1): array
    {
        $row = $this->dao->findCourier($id);
        if ($row === null) {
            throw new OutOfBoundsException('Courier not found.');
        }
        $staffId = (int) $staff['id'];
        $docs = $this->dao->documentsOf([$id])[$id];
        $hasPendingDocs = (bool) array_filter($docs, function (array $d): bool { return $d['status'] === 'pending'; });

        switch ($action) {
            case 'approve':
                if ($row['status'] === 'pending') {
                    $problem = self::courierProblem($docs, true);
                    if ($problem !== null) {
                        throw new DomainException("Can't approve " . $row['name'] . ': ' . $problem . '.');
                    }
                    if (!$this->dao->approveCourier($id, $staffId)) {
                        throw new DomainException('This courier was already reviewed. Reload the page.');
                    }
                } elseif ($row['status'] === 'active' && $hasPendingDocs) {
                    $problem = self::courierProblem($docs, false);
                    if ($problem !== null) {
                        throw new DomainException("Can't approve the new documents: " . $problem . '.');
                    }
                    $this->dao->reviewDocuments($id, 'approved', $staffId, null);
                } else {
                    throw new DomainException('This courier has nothing waiting for approval.');
                }
                break;

            case 'reject':
                if ($row['status'] === 'pending') {
                    if (!$this->dao->rejectCourier($id, $staffId)) {
                        throw new DomainException('This courier was already reviewed. Reload the page.');
                    }
                } elseif ($row['status'] === 'active' && $hasPendingDocs) {
                    $this->dao->reviewDocuments($id, 'rejected', $staffId, 'Rejected by staff: send the document again');
                } else {
                    throw new DomainException('This courier has nothing waiting for approval.');
                }
                break;

            case 'deactivate':
                if (!$this->dao->changeCourierStatus($id, 'active', 'inactive')) {
                    throw new DomainException('Only active couriers can be deactivated.');
                }
                break;

            case 'reactivate':
                if (!$this->dao->changeCourierStatus($id, 'inactive', 'active')) {
                    throw new DomainException('Only deactivated couriers can be reactivated.');
                }
                break;

            default:
                throw new InvalidArgumentException('Unknown action. Use approve, reject, deactivate or reactivate.');
        }
        return $this->couriers($filter, $page);
    }

    /**
     * "Updated documents pending validation": approve or reject one new
     * document of an active courier.
     *
     * @return array the Courier management page again (same filter and page)
     * @throws OutOfBoundsException no document with that id (404)
     * @throws DomainException      already reviewed, account not active, or expired (422)
     */
    public function documentAction(int $docId, string $action, array $staff, string $filter = 'all', int $page = 1): array
    {
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw new InvalidArgumentException('Unknown action. Use approve or reject.');
        }
        $doc = $this->dao->findCourierDocument($docId);
        if ($doc === null) {
            throw new OutOfBoundsException('Document not found.');
        }
        if ($doc['status'] !== 'pending') {
            throw new DomainException('This document was already reviewed. Reload the page.');
        }
        if ($doc['courier_status'] === 'pending') {
            throw new DomainException('This courier account is new: approve or reject the account in "Couriers pending validation".');
        }
        if ($doc['courier_status'] !== 'active') {
            throw new DomainException('Only documents of active couriers can be reviewed here.');
        }
        $label = ProfileService::DOC_LABELS[$doc['doc_type']] ?? 'Document';
        if ($action === 'approve' && $doc['expiry_date'] < date('Y-m-d')) {
            throw new DomainException("Can't approve the new document: " . $label . ' expired on ' . self::date($doc['expiry_date']) . '.');
        }
        $ok = $this->dao->reviewCourierDocument(
            $docId,
            $action === 'approve' ? 'approved' : 'rejected',
            (int) $staff['id'],
            $action === 'approve' ? null : 'Rejected by staff: send the document again',
            self::kindTypes($doc['doc_type'])
        );
        if (!$ok) {
            throw new DomainException('This document was already reviewed. Reload the page.');
        }
        return $this->couriers($filter, $page);
    }

    /**
     * @return array the Vehicle management page again (+ notified: alerts sent)
     */
    public function vehicleAction(int $id, string $action, array $staff, string $filter = 'all', int $page = 1): array
    {
        $row = $this->dao->findVehicle($id);
        if ($row === null) {
            throw new OutOfBoundsException('Vehicle not found.');
        }
        $staffId = (int) $staff['id'];
        $pending = $this->dao->documentsOfVehicles([$id], true)[$id];
        $notified = 0;

        switch ($action) {
            case 'approve':
                if ($row['status'] === 'pending') {
                    $problem = self::vehicleProblem($row, $pending, true);
                    if ($problem !== null) {
                        throw new DomainException("Can't approve " . $row['license_plate'] . ': ' . $problem . '.');
                    }
                    if (!$this->dao->approveVehicle($id, $staffId)) {
                        throw new DomainException('This vehicle was already reviewed. Reload the page.');
                    }
                } elseif (in_array($row['status'], ['approved', 'blocked'], true) && $pending) {
                    $problem = self::vehicleProblem($row, $pending, false);
                    if ($problem !== null) {
                        throw new DomainException("Can't approve the new certificate: " . $problem . '.');
                    }
                    if (!$this->dao->approveVehicleDocuments($id, $staffId)) {
                        throw new DomainException('These certificates were already reviewed. Reload the page.');
                    }
                } else {
                    throw new DomainException('This vehicle has nothing waiting for approval.');
                }
                break;

            case 'reject':
                if ($row['status'] === 'pending') {
                    if (!$this->dao->rejectVehicle($id, $staffId, 'Rejected by staff')) {
                        throw new DomainException('This vehicle was already reviewed. Reload the page.');
                    }
                } elseif ($pending) {
                    $this->dao->rejectVehicleDocuments($id, $staffId, 'Rejected by staff: upload the certificate again');
                } else {
                    throw new DomainException('This vehicle has nothing waiting for approval.');
                }
                break;

            case 'disapprove':
                if (!$this->dao->disapproveVehicle($id, $staffId, 'Expired document not renewed')) {
                    throw new DomainException('Only a vehicle blocked by an expired document can be disapproved.');
                }
                break;

            case 'notify':
                if ($row['status'] !== 'approved') {
                    throw new DomainException('Only approved vehicles with a document about to expire are notified.');
                }
                $notified = AlertService::notifyCourier($id, (int) $row['courier_id'], $staffId);
                break;

            default:
                throw new InvalidArgumentException('Unknown action. Use approve, reject, disapprove or notify.');
        }
        return $this->vehicles($filter, $page) + ['notified' => $notified];
    }

    /* =================== builders =================== */

    /** "Couriers pending validation": the new accounts, with their documents. */
    private function pendingAccounts(): array
    {
        $rows = $this->dao->pendingAccounts();
        $docs = $this->dao->documentsOf(array_column($rows, 'id'));
        $out = [];
        foreach ($rows as $row) {
            $mine = $docs[(int) $row['id']] ?? [];
            $summary = ProfileService::documentsSummary($mine, 'api/approvals.php?document=', (string) $row['name']);
            $problem = self::courierProblem($mine, true);
            $out[] = self::courierBasics($row) + [
                'request'      => 'account',
                'requested_at' => str_replace(' ', 'T', (string) $row['requested_at']),
                'documents'    => $summary,
                'docs_label'   => self::docsLabel($summary),
                'can_approve'  => $problem === null,
                'problem'      => $problem,
            ];
        }
        return $out;
    }

    /**
     * "Updated documents pending validation": the newest new document of
     * each kind per active courier (older ones are replaced when it is
     * reviewed), oldest upload first.
     */
    private function pendingDocuments(): array
    {
        $newest = [];
        foreach ($this->dao->pendingCourierDocuments() as $row) {   // oldest first: the last one wins
            $newest[$row['courier_id'] . ':' . self::kindOf($row['doc_type'])] = $row;
        }
        $out = [];
        foreach ($newest as $row) {
            $doc = ProfileService::documentArray($row, 'api/approvals.php?document=', (string) $row['courier_name']);
            $problem = $doc['state'] === 'expired'
                ? $doc['type_label'] . ' expired on ' . self::date($row['expiry_date']) : null;
            $out[] = $doc + [
                'kind'        => self::kindOf($row['doc_type']),
                'courier'     => ['id' => (int) $row['courier_id'], 'name' => $row['courier_name']],
                'can_approve' => $problem === null,
                'problem'     => $problem,
            ];
        }
        usort($out, function (array $a, array $b): int {
            return [$a['submitted_at'], $a['id']] <=> [$b['submitted_at'], $b['id']];
        });
        return $out;
    }

    private function couriersPage(string $filter, int $page): array
    {
        if (!isset(self::COURIER_FILTERS[$filter])) {
            $filter = 'all';
        }
        [$result, $page, $pages] = $this->page(function (int $limit, int $offset) use ($filter): array {
            return $this->dao->findCouriers(self::COURIER_FILTERS[$filter], $limit, $offset);
        }, $page);

        return [
            'items' => array_map(function (array $row): array {
                return self::courierBasics($row) + [
                    'approved_vehicles' => (int) $row['approved_vehicles'],
                    'action'            => $row['status'] === 'active' ? 'deactivate' : 'reactivate',
                ];
            }, $result['items']),
            'total'     => $result['total'],
            'page'      => $page,
            'pages'     => $pages,
            'page_size' => self::PAGE_SIZE,
            'filter'    => $filter,
        ];
    }

    private function pendingVehicles(): array
    {
        $rows = $this->dao->pendingVehicles();
        $docs = $this->dao->documentsOfVehicles(array_column($rows, 'id'), true);
        $out = [];
        foreach ($rows as $row) {
            $pending = $docs[(int) $row['id']] ?? [];
            $isNew = $row['status'] === 'pending';
            $item = self::vehicleBasics($row) + [
                'request'      => $isNew ? 'vehicle' : 'documents',
                'requested_at' => str_replace(' ', 'T', (string) $row['requested_at']),
            ];
            $files = 0;
            foreach (self::DOC_NAMES as $type => $label) {
                $newest = self::newestOfType($pending, $type);
                $date = $newest !== null ? $newest['expiry_date'] : $row[$type . '_expiry_date'];
                // "New document" only for a vehicle already in use
                $item[$type] = ['date' => $date, 'new' => $newest !== null && !$isNew] + self::state($date);
                $files += ($newest !== null || $row[$type . '_doc'] !== null) ? 1 : 0;
            }
            $problem = self::vehicleProblem($row, $pending, $isNew);
            $item['files'] = $files;
            $item['can_approve'] = $problem === null;
            $item['problem'] = $problem;
            $out[] = $item;
        }
        return $out;
    }

    private function vehiclesPage(string $filter, int $page): array
    {
        if (!isset(self::VEHICLE_FILTERS[$filter])) {
            $filter = 'all';
        }
        [$result, $page, $pages] = $this->page(function (int $limit, int $offset) use ($filter): array {
            return $this->dao->findVehicles(self::VEHICLE_FILTERS[$filter], $limit, $offset);
        }, $page);

        return [
            'items' => array_map(function (array $row): array {
                $item = self::vehicleBasics($row);
                $expiring = $item['insurance']['state'] === 'expiring' || $item['inspection']['state'] === 'expiring';
                // an action only when there is something to do (Figma): "View Document" of a
                // blocked vehicle (the pop-up has Disapprove), "Notify courier" when a document is expiring
                $item['action'] = $row['status'] === 'blocked' ? 'view_document'
                                : ($row['status'] === 'approved' && $expiring ? 'notify' : null);
                return $item;
            }, $result['items']),
            'total'     => $result['total'],
            'page'      => $page,
            'pages'     => $pages,
            'page_size' => self::PAGE_SIZE,
            'filter'    => $filter,
        ];
    }

    /** Loads one page, keeping the page number inside 1..pages. @return array [result, page, pages] */
    private function page(callable $load, int $page): array
    {
        $page = max(1, $page);
        $result = $load(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        $pages = max(1, (int) ceil($result['total'] / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
            $result = $load(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        }
        return [$result, $page, $pages];
    }

    /* =================== rules =================== */

    /**
     * Why the courier (new account) or his new documents can't be
     * approved, or null. Account: both documents must exist and not be
     * expired. New documents: the new ones must not be expired.
     */
    private static function courierProblem(array $docs, bool $isAccount): ?string
    {
        foreach (ProfileService::documentsSummary($docs, '') as $kind) {
            $doc = $kind['pending'] ?? ($isAccount ? $kind['current'] : null);
            if ($doc === null) {
                if ($isAccount) {
                    return 'no ' . strtolower($kind['label']) . ' was sent';
                }
                continue;
            }
            if ($doc['state'] === 'expired') {
                return $doc['type_label'] . ' expired on ' . self::date($doc['expiry_date']);
            }
        }
        return null;
    }

    /**
     * Why the vehicle (new) or its new certificates can't be approved.
     * New vehicle: active courier and both documents valid today.
     */
    private static function vehicleProblem(array $row, array $pending, bool $isNew): ?string
    {
        if ($isNew && $row['courier_status'] !== 'active') {
            return "the courier's account is not active yet";
        }
        foreach (self::DOC_NAMES as $type => $label) {
            $newest = self::newestOfType($pending, $type);
            if ($newest === null && !$isNew) {
                continue;   // only the new certificates are being reviewed
            }
            $date = $newest !== null ? $newest['expiry_date'] : $row[$type . '_expiry_date'];
            if ($date < date('Y-m-d')) {
                return $label . ' expired on ' . self::date($date);
            }
        }
        return null;
    }

    /* =================== shapes =================== */

    private static function courierBasics(array $row): array
    {
        $status = (string) $row['status'];
        return [
            'id'            => (int) $row['id'],
            'name'          => $row['name'],
            'nif'           => isset($row['nif']) ? User::formatNif((string) $row['nif']) : null,
            'email'         => $row['email'],
            'phone'         => $row['phone'] ?? null,
            'status'        => $status,
            'status_label'  => $status === 'inactive' ? 'Deactivated' : (User::STATUS_LABELS[$status] ?? $status),
            'registered_at' => str_replace(' ', 'T', (string) $row['created_at']),
            'member_since'  => isset($row['validated_at']) ? str_replace(' ', 'T', $row['validated_at']) : null,
        ];
    }

    private static function vehicleBasics(array $row): array
    {
        return [
            'id'           => (int) $row['id'],
            'plate'        => $row['license_plate'],
            'type'         => $row['type'],
            'model'        => $row['model'],
            'status'       => $row['status'],
            'status_label' => self::VEHICLE_STATUS[$row['status']] ?? $row['status'],
            'is_active'    => (int) $row['is_active'] === 1,
            'capacity_kg'  => (float) $row['max_weight_kg'],
            'capacity_m3'  => (float) $row['max_vol_m3'],
            'courier'      => ['id' => (int) $row['courier_id'], 'name' => $row['courier_name']],
            'insurance'    => ['date' => $row['insurance_expiry_date'], 'new' => false] + self::state($row['insurance_expiry_date']),
            'inspection'   => ['date' => $row['inspection_expiry_date'], 'new' => false] + self::state($row['inspection_expiry_date']),
        ];
    }

    /** "Citizen card • Licence" / "Passport • Licence" (link of the Documents column, Figma) */
    private static function docsLabel(array $summary): string
    {
        $parts = [];
        foreach ($summary as $kind) {
            $doc = $kind['pending'] ?? $kind['current'];
            if ($doc !== null) {
                $parts[] = ['citizen_card' => 'Citizen card', 'passport' => 'Passport', 'driving_licence' => 'Licence'][$doc['type']];
            }
        }
        return $parts ? implode(' • ', $parts) : 'No documents';
    }

    /** 'identity' (citizen card or passport) | 'licence' */
    private static function kindOf(string $docType): string
    {
        return $docType === 'driving_licence' ? 'licence' : 'identity';
    }

    /** The document types that replace each other (a passport replaces a citizen card). */
    private static function kindTypes(string $docType): array
    {
        return self::kindOf($docType) === 'licence' ? ['driving_licence'] : ['citizen_card', 'passport'];
    }

    /** "insurance_77-AB-90.pdf" (Figma): the stored name is random. */
    private static function vehicleFileName(string $type, string $plate, ?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'pdf';
        return $type . '_' . preg_replace('/[^A-Za-z0-9-]+/', '', $plate) . '.' . $ext;
    }

    private static function newestOfType(array $docs, string $type): ?array
    {
        foreach ($docs as $doc) {   // newest first
            if ($doc['doc_type'] === $type) {
                return $doc;
            }
        }
        return null;
    }

    /** ['state' => expired|expiring|valid, 'days_left' => n] */
    private static function state(?string $date): array
    {
        $s = ProfileService::expiryState($date);
        return ['state' => $s['state'], 'days_left' => $s['days']];
    }

    /**
     * Link of a vehicle certificate as Inês's code stores it: a path
     * inside public_html ("uploads/…", "docs/…") or only a file name
     * (then it is in uploads/).
     */
    private static function fileUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }
        return strpos($path, '/') === false ? 'uploads/' . $path : $path;
    }

    private static function date(string $value): string
    {
        return (new DateTimeImmutable($value))->format('d/m/Y');
    }
}
