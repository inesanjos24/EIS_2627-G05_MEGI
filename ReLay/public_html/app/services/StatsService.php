<?php
require_once __DIR__ . '/../dal/StatsDAO.php';

/**
 * StatsService — indicators of the admin pages (Sprint 2, section 6).
 *
 *   dashboard($period)  Operational dashboard: users, vehicles, orders,
 *                       routes, deliveries per day, top couriers
 *                       period: 7d | 30d | year
 *   finance($period)    Finance: revenue, average price, paid orders,
 *                       RTO fees, revenue per month and by component
 *                       period: month | quarter (last 3 months) | year
 *
 * Here: which dates each period covers and what it is compared with.
 * The counting (GROUP BY) is in StatsDAO.
 */
class StatsService
{
    public const DASHBOARD_PERIODS = ['7d', '30d', 'year'];
    public const FINANCE_PERIODS = ['month', 'quarter', 'year'];

    /** A vehicle document that expires within these days counts as "expiring". */
    public const EXPIRING_DAYS = 30;
    public const TOP_COURIERS = 3;

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    private const MONTHS_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
                                 'August', 'September', 'October', 'November', 'December'];

    private StatsDAO $dao;
    private DateTimeImmutable $today;   // 00:00 of today

    /** @param DateTimeImmutable|null $now null = now (tests can fix the date) */
    public function __construct(?StatsDAO $dao = null, ?DateTimeImmutable $now = null)
    {
        $this->dao = $dao ?? new StatsDAO();
        $this->today = ($now ?? new DateTimeImmutable())->setTime(0, 0);
    }

    /* =================== Operational dashboard =================== */

    public function dashboard(string $period = '7d'): array
    {
        if (!in_array($period, self::DASHBOARD_PERIODS, true)) {
            throw new InvalidArgumentException('Period must be 7d, 30d or year.');
        }
        $tomorrow = $this->today->modify('+1 day');
        [$from, $prevFrom] = $this->dashboardRange($period);
        $prevTo = $from;

        $weekAgo = self::sql($this->today->modify('-6 days'));
        $users = $this->dao->userCounts($weekAgo);
        $vehicles = $this->dao->vehicleCounts($this->today->modify('+' . self::EXPIRING_DAYS . ' days')->format('Y-m-d'));

        $today = $this->dao->ordersByStatus(self::sql($this->today), self::sql($tomorrow));
        $yesterday = $this->dao->ordersByStatus(self::sql($this->today->modify('-1 day')), self::sql($this->today));
        $now = $this->dao->ordersByStatus(self::sql($from), self::sql($tomorrow));
        $before = $this->dao->ordersByStatus(self::sql($prevFrom), self::sql($prevTo));

        return [
            'period'    => ['code' => $period, 'label' => ['7d' => 'last 7 days', '30d' => 'last 30 days', 'year' => 'this year'][$period]],
            'users'     => [
                'clients'          => self::count($users, 'client', 'active'),
                'clients_new'      => self::count($users, 'client', 'active', 'new'),
                'couriers'         => self::count($users, 'courier', 'active'),
                'couriers_new'     => self::count($users, 'courier', 'active', 'new'),
                'staff'            => self::count($users, 'staff', 'active'),
                'staff_pending'    => self::count($users, 'staff', 'pending'),
            ],
            'vehicles'  => $vehicles,
            'orders'    => [
                'today'            => array_sum($today),
                'yesterday'        => array_sum($yesterday),
                'completed_pct'    => self::pct($now['completed'] ?? 0, array_sum($now)),
                'completed_pct_before' => self::pct($before['completed'] ?? 0, array_sum($before)),
                'cancelled_pct'    => self::pct($now['cancelled'] ?? 0, array_sum($now)),
                'cancelled_pct_before' => self::pct($before['cancelled'] ?? 0, array_sum($before)),
                'by_status'        => self::statusGroups($now),
            ],
            'routes'    => $this->dao->activeRoutes(),
            'deliveries' => $this->deliverySeries($period, $from, $tomorrow),
            'top_couriers' => array_map(function ($c) {
                return $c + ['on_time_pct' => self::pct($c['on_time'], $c['deliveries'])];
            }, $this->dao->topCouriers(self::sql($this->today->modify('first day of this month')), self::sql($tomorrow), self::TOP_COURIERS)),
        ];
    }

    /** [start of the period, start of the period before it] */
    private function dashboardRange(string $period): array
    {
        if ($period === 'year') {
            $from = $this->today->setDate((int) $this->today->format('Y'), 1, 1);
            return [$from, $from->modify('-1 year')];
        }
        $days = $period === '7d' ? 7 : 30;
        $from = $this->today->modify('-' . ($days - 1) . ' days');
        return [$from, $from->modify("-$days days")];
    }

    /** Deliveries per day (7d, 30d) or per month (year), with every slot present. */
    private function deliverySeries(string $period, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $labels = [];
        $values = [];
        if ($period === 'year') {
            $counts = $this->dao->deliveries(self::sql($from), self::sql($to), '%Y-%m');
            for ($m = $from; $m < $to; $m = $m->modify('+1 month')) {
                $labels[] = self::MONTHS[(int) $m->format('n') - 1];
                $values[] = $counts[$m->format('Y-m')] ?? 0;
            }
            $title = 'Deliveries per month';
        } elseif ($period === '7d') {
            $counts = $this->dao->deliveries(self::sql($from), self::sql($to), '%Y-%m-%d');
            for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
                $labels[] = $d->format('D');
                $values[] = $counts[$d->format('Y-m-d')] ?? 0;
            }
            $title = 'Deliveries per day';
        } else {
            // 30 bars don't fit: the last 4 weeks, each labelled by its first day
            $start = $to->modify('-28 days');
            $counts = $this->dao->deliveries(self::sql($start), self::sql($to), '%Y-%m-%d');
            for ($w = $start; $w < $to; $w = $w->modify('+7 days')) {
                $sum = 0;
                for ($d = $w, $end = $w->modify('+7 days'); $d < $end; $d = $d->modify('+1 day')) {
                    $sum += $counts[$d->format('Y-m-d')] ?? 0;
                }
                $labels[] = $w->format('j') . ' ' . self::MONTHS[(int) $w->format('n') - 1];
                $values[] = $sum;
            }
            $title = 'Deliveries per week';
        }
        return ['title' => $title, 'labels' => $labels, 'values' => $values];
    }

    /** The five groups of the "Orders by status" donut, in percent of the period. */
    private static function statusGroups(array $byStatus): array
    {
        $groups = [
            'completed'   => ($byStatus['completed'] ?? 0),
            'in_progress' => ($byStatus['in_progress'] ?? 0) + ($byStatus['rto_hold'] ?? 0),
            'initiated'   => ($byStatus['initiated'] ?? 0),
            'pending'     => ($byStatus['pending'] ?? 0),
            // closed without being delivered: cancelled, or returned to the origin (WP4)
            'cancelled'   => ($byStatus['cancelled'] ?? 0) + ($byStatus['returned'] ?? 0),
        ];
        $total = array_sum($groups);
        $out = [];
        foreach ($groups as $key => $n) {
            $out[] = ['status' => $key, 'total' => $n, 'pct' => self::pct($n, $total)];
        }
        return $out;
    }

    /* =================== Finance =================== */

    public function finance(string $period = 'month'): array
    {
        if (!in_array($period, self::FINANCE_PERIODS, true)) {
            throw new InvalidArgumentException('Period must be month, quarter or year.');
        }
        $month = $this->today->modify('first day of this month');
        switch ($period) {
            case 'month':
                $from = $month;
                $to = $month->modify('+1 month');
                $prevFrom = $month->modify('-1 month');
                $label = self::MONTHS_LONG[(int) $from->format('n') - 1] . ' ' . $from->format('Y');
                $compare = self::MONTHS_LONG[(int) $prevFrom->format('n') - 1];
                break;
            case 'quarter':
                $from = $month->modify('-2 months');
                $to = $month->modify('+1 month');
                $prevFrom = $from->modify('-3 months');
                $label = self::monthSpan($from, $month, true);
                $compare = self::monthSpan($prevFrom, $from->modify('-1 month'), false);
                break;
            default:
                $from = $this->today->setDate((int) $this->today->format('Y'), 1, 1);
                $to = $from->modify('+1 year');
                $prevFrom = $from->modify('-1 year');
                $label = $from->format('Y');
                $compare = $prevFrom->format('Y');
        }

        $revenue = $this->dao->revenue(self::sql($from), self::sql($to));
        $revenueBefore = $this->dao->revenue(self::sql($prevFrom), self::sql($from));
        $orders = $this->dao->paidOrders(self::sql($from), self::sql($to));
        $ordersBefore = $this->dao->paidOrders(self::sql($prevFrom), self::sql($from));

        // components of the price + RTO fees, in percent of the sum
        $parts = ['base' => $orders['base'], 'distance' => $orders['distance'],
                  'weight' => $orders['weight'], 'rto' => $revenue['rto']];
        $sum = array_sum($parts);
        $components = [];
        foreach ($parts as $key => $value) {
            $components[] = ['component' => $key, 'amount' => round($value, 2), 'pct' => self::pct($value, $sum)];
        }

        return [
            'period'        => ['code' => $period, 'label' => $label, 'compare_label' => $compare],
            'revenue'       => round($revenue['total'], 2),
            'revenue_before' => round($revenueBefore['total'], 2),
            'avg_price'     => round($orders['avg_price'], 2),
            'avg_price_before' => round($ordersBefore['avg_price'], 2),
            'paid_orders'   => $orders['paid'],
            'awaiting_payment' => $this->dao->awaitingPayment(),
            'rto_fees'      => round($revenue['rto'], 2),
            'rto_orders'    => $this->dao->rtoOrders(self::sql($from), self::sql($to)),
            'per_month'     => $this->revenueSeries($period, $month),
            'components'    => $components,
        ];
    }

    /** Revenue per month: the last 6 months, or January → this month for "year". */
    private function revenueSeries(string $period, DateTimeImmutable $month): array
    {
        $from = $period === 'year'
            ? $month->setDate((int) $month->format('Y'), 1, 1)
            : $month->modify('-5 months');
        $to = $month->modify('+1 month');
        $amounts = $this->dao->revenuePerMonth(self::sql($from), self::sql($to));
        $labels = [];
        $values = [];
        for ($m = $from; $m < $to; $m = $m->modify('+1 month')) {
            $labels[] = self::MONTHS[(int) $m->format('n') - 1];
            $values[] = round($amounts[$m->format('Y-m')] ?? 0, 2);
        }
        return ['labels' => $labels, 'values' => $values];
    }

    /* =================== helpers =================== */

    /** "October – December 2026" / "Jul – Sep" */
    private static function monthSpan(DateTimeImmutable $a, DateTimeImmutable $b, bool $long): string
    {
        $names = $long ? self::MONTHS_LONG : self::MONTHS;
        $text = $names[(int) $a->format('n') - 1];
        if ($long && $a->format('Y') !== $b->format('Y')) {
            $text .= ' ' . $a->format('Y');
        }
        $text .= ' – ' . $names[(int) $b->format('n') - 1];
        return $long ? $text . ' ' . $b->format('Y') : $text;
    }

    private static function count(array $users, string $role, string $status, string $key = 'total'): int
    {
        return $users[$role][$status][$key] ?? 0;
    }

    /** Percentage with one decimal; 0 when there is nothing to divide by. */
    private static function pct(float $part, float $total): float
    {
        return $total > 0 ? round($part / $total * 100, 1) : 0.0;
    }

    private static function sql(DateTimeImmutable $d): string
    {
        return $d->format('Y-m-d H:i:s');
    }
}
