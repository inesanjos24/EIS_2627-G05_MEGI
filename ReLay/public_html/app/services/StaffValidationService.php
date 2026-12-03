<?php
require_once __DIR__ . '/../dal/StaffValidationDAO.php';

/**
 * StaffValidationService — rules of the Staff management page.
 *
 * Forum (Staff account, 13/10): staff create their own account and it
 * stays on hold until the administrator validates it.
 * Feedback 25/11: full list of staff; deactivate keeps the account and
 * its history (the person can't sign in) and reactivate turns it back on.
 *
 *   action       from       to         admin_activity
 *   validate     pending    active     staff_validated
 *   reject       pending    rejected   staff_rejected
 *   deactivate   active     inactive   staff_deactivated
 *   reactivate   inactive   active     staff_reactivated
 *
 * Signing in with an 'inactive' or 'rejected' account is refused by
 * Auth (Raul).
 */
class StaffValidationService
{
    public const PAGE_SIZE = 10;

    /** Status filter of "All staff" → statuses in the database. */
    public const FILTERS = [
        'all'      => ['active', 'inactive'],
        'active'   => ['active'],
        'inactive' => ['inactive'],
    ];

    public const ACTIONS = [
        'validate'   => ['pending',  'active',   'staff_validated'],
        'reject'     => ['pending',  'rejected', 'staff_rejected'],
        'deactivate' => ['active',   'inactive', 'staff_deactivated'],
        'reactivate' => ['inactive', 'active',   'staff_reactivated'],
    ];

    private StaffValidationDAO $dao;

    public function __construct(?StaffValidationDAO $dao = null)
    {
        $this->dao = $dao ?? new StaffValidationDAO();
    }

    /**
     * Everything the page shows: pending requests, one page of staff, KPIs.
     * An unknown filter is treated as "all"; the page is kept in range.
     */
    public function overview(string $filter = 'all', int $page = 1): array
    {
        $statuses = self::FILTERS[$filter] ?? self::FILTERS['all'];
        $page = max(1, $page);

        $result = $this->dao->findStaff($statuses, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        $pages = max(1, (int) ceil($result['total'] / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
            $result = $this->dao->findStaff($statuses, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        }

        return [
            'pending' => $this->dao->findPending(),
            'staff'   => [
                'items'     => $result['items'],
                'total'     => $result['total'],
                'page'      => $page,
                'pages'     => $pages,
                'page_size' => self::PAGE_SIZE,
            ],
            'counts'  => $this->dao->counts(),
        ];
    }

    /**
     * Validate / reject / deactivate / reactivate one account.
     *
     * @return array{staff: array, counts: array}
     * @throws InvalidArgumentException unknown action (422)
     * @throws OutOfBoundsException     no staff account with that id (404)
     * @throws DomainException          the account is not in the right status (422)
     */
    public function apply(int $id, string $action, ?int $adminId = null, ?string $reason = null): array
    {
        if (!isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException('Unknown action. Use validate, reject, deactivate or reactivate.');
        }
        [$from, $to, $log] = self::ACTIONS[$action];

        $reason = $reason !== null ? trim($reason) : null;
        if ($reason !== null && mb_strlen($reason) > 255) {
            throw new InvalidArgumentException('The reason can have at most 255 characters.');
        }

        $staff = $this->dao->find($id);
        if ($staff === null) {
            throw new OutOfBoundsException('Staff account not found.');
        }
        if ($staff['status'] !== $from
            || !$this->dao->changeStatus($id, $from, $to, $adminId, $log, $reason !== '' ? $reason : null)) {
            throw new DomainException(self::wrongStatus($action, $staff['status']));
        }

        return ['staff' => $this->dao->find($id), 'counts' => $this->dao->counts()];
    }

    private static function wrongStatus(string $action, string $status): string
    {
        $now = [
            'pending'  => 'is still waiting for validation',
            'active'   => 'is already active',
            'inactive' => 'is already deactivated',
            'rejected' => 'was rejected',
        ][$status] ?? "is $status";
        return "Can't $action this account: it $now.";
    }
}
