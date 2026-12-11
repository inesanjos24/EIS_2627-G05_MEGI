<?php
require_once __DIR__ . '/../core/Database.php';

class ProductDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** The client's products that were not deleted, oldest first. */
    public function findByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT p.ref, p.description, pc.name AS category, p.weight_kg, p.volume_m3, p.created_at
               FROM products p
               JOIN product_categories pc ON pc.id = p.category_id
              WHERE p.client_id = :id AND p.deleted_at IS NULL
              ORDER BY p.id"
        );
        $stmt->execute([':id' => $clientId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
