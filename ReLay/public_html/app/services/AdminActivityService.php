<?php
require_once __DIR__ . '/../dal/AdminActivityDAO.php';

/**
 * AdminActivityService — "Recent activity" on the admin Profile page.
 *
 * Actions in admin_activity:
 *   staff_validated / staff_rejected / staff_deactivated / staff_reactivated
 *       StaffValidationService
 *   pricing_updated   PricingService
 *   csv_imported / csv_exported   CsvService
 *   profile_updated   the admin's own profile (api/profile.php)
 */
class AdminActivityService
{
    public const DEFAULT_LIMIT = 4;   // the Figma shows four lines
    public const MAX_LIMIT = 50;

    private AdminActivityDAO $dao;

    public function __construct(?AdminActivityDAO $dao = null)
    {
        $this->dao = $dao ?? new AdminActivityDAO();
    }

    /** The latest actions; the limit is kept between 1 and MAX_LIMIT. */
    public function recent(?int $limit = null): array
    {
        $limit = $limit ?? self::DEFAULT_LIMIT;
        return $this->dao->findRecent(max(1, min(self::MAX_LIMIT, $limit)));
    }
}
