<?php
require_once __DIR__ . '/../dal/PublicStatsDAO.php';

/**
 * PublicStatsService — "Relay in numbers" on the home page, for
 * visitors without an account (statement, section 3: routes made in
 * the day, couriers, and vehicles by type; Figma: deliveries completed,
 * active couriers, approved vehicles by type, on-time deliveries).
 */
class PublicStatsService
{
    private PublicStatsDAO $dao;

    public function __construct(?PublicStatsDAO $dao = null)
    {
        $this->dao = $dao ?? new PublicStatsDAO();
    }

    public function get(): array
    {
        $byType = $this->dao->vehiclesByType();
        $deliveries = $this->dao->deliveries();
        return [
            'routes_today'    => $this->dao->routesToday(),
            'deliveries'      => $deliveries,
            // "On-time deliveries" card (Figma): % of the completed deliveries, null before the first one
            'on_time_pct'     => $deliveries['total'] > 0 ? round(100 * $deliveries['on_time'] / $deliveries['total'], 1) : null,
            'active_couriers' => $this->dao->activeCouriers(),
            'vehicles_total'  => array_sum(array_column($byType, 'vehicles')),
            'vehicles_by_type'=> $byType,
            'updated_at'      => date('Y-m-d\TH:i:s'),
        ];
    }
}
