<?php
require_once __DIR__ . '/../dal/ProductDAO.php';

class ProductService
{
    private ProductDAO $dao;

    public function __construct(?ProductDAO $dao = null)
    {
        $this->dao = $dao ?? new ProductDAO();
    }

    /** The client's products, in the shape of js/data.js (clientProducts). */
    public function listForClient(array $client): array
    {
        return array_map(function (array $p): array {
            return [
                'ref'         => $p['ref'],
                'description' => $p['description'],
                'category'    => $p['category'],
                'weight_kg'   => (float) $p['weight_kg'],
                'volume_m3'   => (float) $p['volume_m3'],
                'created_at'  => date('d/m/Y', strtotime($p['created_at'])),
            ];
        }, $this->dao->findByClient((int) $client['id']));
    }
}
