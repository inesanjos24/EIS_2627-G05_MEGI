<?php
require_once __DIR__ . '/../core/Database.php';

class ProductDAO
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /** The client's products that were not deleted, oldest first, with how many orders use each. */
    public function findByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            "SELECT p.id, p.ref, p.description, pc.name AS category, p.weight_kg, p.volume_m3, p.created_at,
                    (SELECT COUNT(DISTINCT op.order_id) FROM order_products op WHERE op.product_id = p.id) AS orders_count
               FROM products p
               JOIN product_categories pc ON pc.id = p.category_id
              WHERE p.client_id = :id AND p.deleted_at IS NULL
              ORDER BY p.id"
        );
        $stmt->execute([':id' => $clientId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** One product of the client (not deleted), or null. */
    public function findByRef(int $clientId, string $ref): ?array
    {
        foreach ($this->findByClient($clientId) as $p) {
            if ($p['ref'] === $ref) {
                return $p;
            }
        }
        return null;
    }

    /** Orders not closed yet that use the product. */
    public function activeOrdersCount(int $productId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(DISTINCT o.id)
               FROM order_products op
               JOIN orders o ON o.id = op.order_id
              WHERE op.product_id = :id AND o.status IN ('pending', 'initiated', 'in_progress', 'rto_hold')"
        );
        $stmt->execute([':id' => $productId]);
        return (int) $stmt->fetchColumn();
    }

    public function descriptionTaken(int $clientId, string $description, ?int $exceptId = null): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM products
              WHERE client_id = :client AND deleted_at IS NULL
                AND LOWER(description) = LOWER(:description) AND id <> :except"
        );
        $stmt->execute([':client' => $clientId, ':description' => $description, ':except' => $exceptId ?? 0]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function categoryId(string $name): ?int
    {
        $stmt = $this->db->prepare("SELECT id FROM product_categories WHERE name = :name");
        $stmt->execute([':name' => $name]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** Saves a new product with the next free ref of the client (P-001, P-002…) and returns the ref. */
    public function insert(int $clientId, int $categoryId, string $description, float $weightKg, float $volumeM3): string
    {
        $this->db->beginTransaction();
        try {
            // deleted products keep their ref, so the count goes on from the highest one ever used
            $stmt = $this->db->prepare(
                "SELECT COALESCE(MAX(CAST(SUBSTRING(ref, 3) AS UNSIGNED)), 0)
                   FROM products WHERE client_id = :id FOR UPDATE"
            );
            $stmt->execute([':id' => $clientId]);
            $ref = sprintf('P-%03d', (int) $stmt->fetchColumn() + 1);

            $stmt = $this->db->prepare(
                "INSERT INTO products (client_id, category_id, ref, description, weight_kg, volume_m3)
                 VALUES (:client, :category, :ref, :description, :weight, :volume)"
            );
            $stmt->execute([':client' => $clientId, ':category' => $categoryId, ':ref' => $ref,
                            ':description' => $description, ':weight' => $weightKg, ':volume' => $volumeM3]);
            $this->db->commit();
            return $ref;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function update(int $productId, int $categoryId, string $description, float $weightKg, float $volumeM3): void
    {
        $stmt = $this->db->prepare(
            "UPDATE products SET category_id = :category, description = :description,
                    weight_kg = :weight, volume_m3 = :volume
              WHERE id = :id AND deleted_at IS NULL"
        );
        $stmt->execute([':category' => $categoryId, ':description' => $description,
                        ':weight' => $weightKg, ':volume' => $volumeM3, ':id' => $productId]);
    }

    /** Soft delete: the orders that used it keep showing it. */
    public function softDelete(int $productId): void
    {
        $stmt = $this->db->prepare("UPDATE products SET deleted_at = NOW() WHERE id = :id AND deleted_at IS NULL");
        $stmt->execute([':id' => $productId]);
    }
}
