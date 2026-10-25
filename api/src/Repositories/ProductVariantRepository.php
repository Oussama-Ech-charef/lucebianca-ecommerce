<?php

namespace App\Repositories;

use App\Core\ConflictException;
use App\Core\ValidationException;
use App\Models\Variant;

/**
 * ProductVariantRepository — persistence for product_variants.
 *
 * Every size/color combination of a product. All queries are PDO prepared
 * statements. A UNIQUE(product_id, size, color) and UNIQUE(sku) live in the
 * schema, so duplicate combos / duplicate SKUs raise an integrity error.
 */
final class ProductVariantRepository extends Repository
{
    /**
     * Creates a variant for a product.
     *
     * @param int         $productId     Parent product id.
     * @param string      $size          Size label (S, M, L...).
     * @param string      $color         Color label.
     * @param string      $sku           Unique stock reference.
     * @param string|null $price         Optional override (null = product base_price).
     * @param int         $stockQuantity Available stock.
     *
     * @return int Auto-increment id of the new record.
     */
    public function create(
        int $productId,
        string $size,
        string $color,
        string $sku,
        ?string $price,
        int $stockQuantity
    ): int {
        $stmt = $this->db->prepare(
            'INSERT INTO product_variants (product_id, size, color, sku, price, stock_quantity)
             VALUES (:product_id, :size, :color, :sku, :price, :stock_quantity)'
        );
        $stmt->bindValue(':product_id', $productId, \PDO::PARAM_INT);
        $stmt->bindValue(':size', $size);
        $stmt->bindValue(':color', $color);
        $stmt->bindValue(':sku', $sku);
        $stmt->bindValue(':price', $price);
        $stmt->bindValue(':stock_quantity', $stockQuantity, \PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    /**
     * Lists a product's variants ordered by id.
     *
     * @return array<int, Variant>
     */
    public function listByProduct(int $productId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM product_variants WHERE product_id = :product_id ORDER BY id'
        );
        $stmt->bindValue(':product_id', $productId, \PDO::PARAM_INT);
        $stmt->execute();

        return array_map(
            static fn (array $row): Variant => Variant::fromRow($row),
            $stmt->fetchAll()
        );
    }

    /**
     * Finds a variant by id.
     */
    public function findById(int $id): ?Variant
    {
        $stmt = $this->db->prepare('SELECT * FROM product_variants WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch();
        return $row === false ? null : Variant::fromRow($row);
    }

    /**
     * Updates a variant's whitelisted fields.
     *
     * @param array<string, mixed> $fields Subset of size, color, sku, price, stock_quantity
     */
    public function update(int $id, array $fields, ?int $expectedStockQuantity = null): void
    {
        $changesStock = array_key_exists('stock_quantity', $fields);
        if ($changesStock && $expectedStockQuantity === null) {
            throw new ValidationException(['expected_stock_quantity' => 'Reload the current stock before changing its quantity.']);
        }
        $ownsTransaction = $changesStock && !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }
        try {
            if ($changesStock) {
                $locked = $this->db->prepare('SELECT stock_quantity FROM product_variants WHERE id = :id FOR UPDATE');
                $locked->bindValue(':id', $id, \PDO::PARAM_INT);
                $locked->execute();
                $stock = $locked->fetchColumn();
                $locked->closeCursor();
                if ($stock === false || (int) $stock !== $expectedStockQuantity) {
                    throw new ConflictException('Stock changed while this variant was open. Reload and review the current quantity.');
                }
            }
            $this->writeFields($id, $fields, $changesStock ? $expectedStockQuantity : null);
            if ($ownsTransaction) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function writeFields(int $id, array $fields, ?int $expectedStockQuantity): void
    {
        $allowed = ['size', 'color', 'sku', 'price', 'stock_quantity'];
        $sets = [];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $sets[] = "{$key} = :{$key}";
        }
        if ($sets === []) {
            return;
        }
        $stmt = $this->db->prepare('UPDATE product_variants SET ' . implode(', ', $sets) . ' WHERE id = :id'
            . ($expectedStockQuantity !== null ? ' AND stock_quantity = :expected_stock' : ''));
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        if ($expectedStockQuantity !== null) {
            $stmt->bindValue(':expected_stock', $expectedStockQuantity, \PDO::PARAM_INT);
        }
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            if ($key === 'stock_quantity') {
                $stmt->bindValue(":{$key}", (int) $value, \PDO::PARAM_INT);
            } elseif ($key === 'price') {
                $stmt->bindValue(":{$key}", $value === '' || $value === null ? null : (string) $value);
            } else {
                $stmt->bindValue(":{$key}", (string) $value);
            }
        }
        $stmt->execute();
    }

    /**
     * Deletes a variant.
     */
    public function delete(int $id): void
    {
        $stmt = $this->db->prepare('DELETE FROM product_variants WHERE id = :id');
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Whether any of a product's variants appear on an order line.
     *
     * Drives the hard-delete guard (destroy): if true, deleting the product
     * would cascade into product_variants and then hit order_items' explicit
     * ON DELETE RESTRICT — so the caller must refuse and demand deactivation.
     */
    public function isOrdered(int $productId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT EXISTS(
                SELECT 1 FROM order_items oi
                JOIN product_variants v ON v.id = oi.product_variant_id
                WHERE v.product_id = :product_id
             ) AS ordered'
        );
        $stmt->bindValue(':product_id', $productId, \PDO::PARAM_INT);
        $stmt->execute();

        return (bool) $stmt->fetchColumn();
    }
}
