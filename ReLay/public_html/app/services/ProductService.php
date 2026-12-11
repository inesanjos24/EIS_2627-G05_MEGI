<?php
require_once __DIR__ . '/../dal/ProductDAO.php';

/** 422: the fields that are wrong (field name => message), like the product form. */
class ProductValidationException extends InvalidArgumentException
{
    private array $errors;

    public function __construct(array $errors)
    {
        parent::__construct(reset($errors));
        $this->errors = $errors;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

/** 409: the product can't be changed or deleted because of its orders. */
class ProductLockedException extends RuntimeException
{
}

class ProductService
{
    // the same limits as the form in client-products.html
    public const MAX_WEIGHT_KG = 3500;
    public const MAX_VOLUME_M3 = 20;
    public const MAX_DESCRIPTION = 60;

    private ProductDAO $dao;

    public function __construct(?ProductDAO $dao = null)
    {
        $this->dao = $dao ?? new ProductDAO();
    }

    /** The client's products, in the shape js/client.js draws. */
    public function listForClient(array $client): array
    {
        return array_map([self::class, 'shape'], $this->dao->findByClient((int) $client['id']));
    }

    public function create(array $client, array $input): array
    {
        $clientId = (int) $client['id'];
        $p = $this->validate($clientId, $input, null);
        $ref = $this->dao->insert($clientId, $p['category_id'], $p['description'], $p['weight_kg'], $p['volume_m3']);
        return self::shape($this->dao->findByRef($clientId, $ref));
    }

    /** Only a product that no order uses: changing it would change the weight of past orders. */
    public function update(array $client, string $ref, array $input): array
    {
        $clientId = (int) $client['id'];
        $old = $this->find($clientId, $ref);
        if ((int) $old['orders_count'] > 0) {
            throw new ProductLockedException('This product is used in ' . $old['orders_count'] .
                ((int) $old['orders_count'] === 1 ? ' order' : ' orders') . ', so it can\'t be changed. Register a new product instead.');
        }
        $p = $this->validate($clientId, $input, (int) $old['id']);
        $this->dao->update((int) $old['id'], $p['category_id'], $p['description'], $p['weight_kg'], $p['volume_m3']);
        return self::shape($this->dao->findByRef($clientId, $ref));
    }

    /** Soft delete; not while an order that is still open uses it. */
    public function delete(array $client, string $ref): void
    {
        $old = $this->find((int) $client['id'], $ref);
        $open = $this->dao->activeOrdersCount((int) $old['id']);
        if ($open > 0) {
            throw new ProductLockedException('This product is in ' . $open . ($open === 1 ? ' order' : ' orders') .
                ' that is not closed yet. You can delete it after the delivery.');
        }
        $this->dao->softDelete((int) $old['id']);
    }

    private function find(int $clientId, string $ref): array
    {
        $p = $this->dao->findByRef($clientId, $ref);
        if ($p === null) {
            throw new OutOfBoundsException('Product ' . $ref . ' was not found.');
        }
        return $p;
    }

    private function validate(int $clientId, array $input, ?int $exceptId): array
    {
        $errors = [];

        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '') {
            $errors['description'] = 'Enter a description.';
        } elseif (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $errors['description'] = 'Use at most ' . self::MAX_DESCRIPTION . ' characters.';
        } elseif ($this->dao->descriptionTaken($clientId, $description, $exceptId)) {
            $errors['description'] = 'You already have a product with this description.';
        }

        $categoryId = $this->dao->categoryId((string) ($input['category'] ?? ''));
        if ($categoryId === null) {
            $errors['category'] = 'Choose a category.';
        }

        $weight = self::number($input['weight_kg'] ?? null);
        if ($weight === null || $weight <= 0 || $weight > self::MAX_WEIGHT_KG) {
            $errors['weight_kg'] = 'The weight must be more than 0 and at most ' . self::MAX_WEIGHT_KG . ' kg.';
        }

        $volume = self::number($input['volume_m3'] ?? null);
        if ($volume === null || $volume <= 0 || $volume > self::MAX_VOLUME_M3) {
            $errors['volume_m3'] = 'The volume must be more than 0 and at most ' . self::MAX_VOLUME_M3 . ' m³.';
        }

        if ($errors) {
            throw new ProductValidationException($errors);
        }
        return ['description' => $description, 'category_id' => $categoryId,
                'weight_kg' => round($weight, 3), 'volume_m3' => round($volume, 4)];
    }

    /** 2.5, "2.5" or "2,5" → 2.5; anything else → null */
    private static function number($value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $value = str_replace(',', '.', trim((string) $value));
        return is_numeric($value) ? (float) $value : null;
    }

    private static function shape(array $p): array
    {
        return [
            'ref'         => $p['ref'],
            'description' => $p['description'],
            'category'    => $p['category'],
            'weight_kg'   => (float) $p['weight_kg'],
            'volume_m3'   => (float) $p['volume_m3'],
            'created_at'  => date('d/m/Y', strtotime($p['created_at'])),
            'orders'      => (int) $p['orders_count'],
        ];
    }
}
