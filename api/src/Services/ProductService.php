<?php

namespace App\Services;

use App\Core\ValidationException;
use App\Models\Product;
use App\Repositories\ProductRepository;

/**
 * ProductService — business logic for products.
 *
 * Repositories own SQL; Services own business rules (price calculation,
 * stock handling, SEO payload assembly). Controllers delegate here.
 */
final class ProductService
{
    private ProductRepository $products;

    public function __construct()
    {
        $this->products = new ProductRepository();
    }

    /**
     * Public storefront listing with active-only filter.
     *
     * @return array{items: array<int, Product>, total: int}
     */
    public function listActive(int $page, int $perPage, array $filters): array
    {
        return $this->products->paginate($page, $perPage, $filters);
    }

    /**
     * Legacy no-op placeholder intent: future complex operations (bundles,
     * price rules) will be layered here without touching repositories.
     */
    public function getActiveBySlug(string $slug): ?Product
    {
        return $this->products->findActiveBySlug($slug);
    }

    /** Validate catalog request shapes independently of HTTP transport. */
    public static function assertProductBoundary(array $body): void
    {
        $errors = [];
        foreach (['name' => 150, 'slug' => 180, 'meta_title' => 160, 'meta_description' => 320] as $field => $maximum) {
            if (!array_key_exists($field, $body)) continue;
            if (!is_string($body[$field])) $errors[$field] = 'Value must be text.';
            elseif (mb_strlen(trim($body[$field])) > $maximum) $errors[$field] = 'Value must be at most ' . $maximum . ' characters.';
        }
        if (array_key_exists('description', $body) && $body['description'] !== null) {
            if (!is_string($body['description'])) $errors['description'] = 'Description must be text or null.';
            elseif (strlen($body['description']) > 65535) $errors['description'] = 'Description must fit within 65535 UTF-8 bytes.';
        }
        foreach (['base_price', 'sale_price'] as $field) {
            if (array_key_exists($field, $body) && !(($field === 'sale_price' && $body[$field] === null) || self::isPriceScalar($body[$field]))) $errors[$field] = 'Price must be a decimal amount.';
        }
        if (array_key_exists('category_id', $body) && $body['category_id'] !== null && $body['category_id'] !== '' && !self::isUnsignedInteger($body['category_id'], 1)) $errors['category_id'] = 'Category must be a valid positive integer.';
        if (array_key_exists('is_active', $body) && !is_bool($body['is_active']) && !in_array($body['is_active'], [0, 1, '0', '1'], true)) $errors['is_active'] = 'is_active must be 0 or 1.';
        if (array_key_exists('variants', $body)) {
            if (!is_array($body['variants'])) {
                $errors['variants'] = 'Variants must be an array.';
            } else foreach ($body['variants'] as $index => $variant) {
                if (!is_array($variant)) $errors['variants.' . $index] = 'Each variant must be an object.';
                else $errors += self::variantBoundaryErrors($variant, 'variants.' . $index . '.');
            }
        }
        if ($errors !== []) throw new ValidationException($errors);
    }

    public static function assertVariantBoundary(array $body, string $prefix = '', bool $requireStockExpectation = false): void
    {
        $errors = self::variantBoundaryErrors($body, $prefix, $requireStockExpectation);
        if ($errors !== []) throw new ValidationException($errors);
    }

    private static function variantBoundaryErrors(array $body, string $prefix = '', bool $requireStockExpectation = false): array
    {
        $errors = [];
        foreach (['size' => 10, 'color' => 50, 'sku' => 60] as $field => $maximum) if (array_key_exists($field, $body)) {
            if (!is_string($body[$field])) $errors[$prefix . $field] = 'Value must be text.';
            elseif (mb_strlen(trim($body[$field])) > $maximum) $errors[$prefix . $field] = 'Value must be at most ' . $maximum . ' characters.';
        }
        if (array_key_exists('price', $body) && $body['price'] !== null && !self::isPriceScalar($body['price'])) $errors[$prefix . 'price'] = 'Price must be a decimal amount or null.';
        if (array_key_exists('stock_quantity', $body)) {
            if (!self::isUnsignedInteger($body['stock_quantity'])) $errors[$prefix . 'stock_quantity'] = 'Stock quantity must be an integer between 0 and 4294967295.';
            if ($requireStockExpectation && (!array_key_exists('expected_stock_quantity', $body) || !self::isUnsignedInteger($body['expected_stock_quantity']))) $errors[$prefix . 'expected_stock_quantity'] = 'Reload the current stock before changing its quantity.';
        }
        return $errors;
    }
    private static function isPriceScalar(mixed $value): bool { return is_string($value) || is_int($value) || (is_float($value) && is_finite($value)); }
    private static function isUnsignedInteger(mixed $value, int $minimum = 0): bool { if (is_int($value)) return $value >= $minimum && $value <= 4294967295; if (!is_string($value) || $value === '' || !ctype_digit($value)) return false; $digits = ltrim($value, '0'); $digits = $digits === '' ? '0' : $digits; return (strlen($digits) < 10 || (strlen($digits) === 10 && strcmp($digits, '4294967295') <= 0)) && (int) $digits >= $minimum; }
}
