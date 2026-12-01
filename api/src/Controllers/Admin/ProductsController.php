<?php

namespace App\Controllers\Admin;

use App\Core\Cache;
use App\Core\ConflictException;
use App\Core\Database;
use App\Core\Request;
use App\Core\Slugger;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Controllers\Controller;
use App\Models\Product;
use App\Models\Variant;
use App\Repositories\CategoryRepository;
use App\Repositories\ProductImageRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ProductVariantRepository;
use App\Services\CloudinaryService;
use App\Services\ProductService;
use PDO;
use PDOException;
use RuntimeException;

/**
 * ProductsController — admin product management (protected by JWT admin role).
 *
 * Full CRUD + multi-image upload (Cloudinary).
 *
 * destroy() refuses hard-deletion when any variant of the product appears in
 * order_items (spec section 4.1: the schema's product_variants -> order_items
 * FK is ON DELETE RESTRICT, so deleting an ordered product would fail at the
 * database layer). Such products can only be deactivated via is_active.
 */
final class ProductsController extends Controller
{
    private ProductRepository $products;
    private ProductVariantRepository $variants;
    private ProductImageRepository $images;
    private CategoryRepository $categories;
    private Cache $cache;

    public function __construct()
    {
        $this->products   = new ProductRepository();
        $this->variants   = new ProductVariantRepository();
        $this->images     = new ProductImageRepository();
        $this->categories = new CategoryRepository();
        $this->cache      = new Cache();
        // CloudinaryService is created lazily inside uploadImages() so product
        // CRUD keeps working even if Cloudinary is down or misconfigured.
    }

    /**
     * GET /api/admin/products — all products (active AND paused) with pagination.
     *
     * Same pagination shape as the public endpoint, but is_active is not
     * forced on (activeOnly = false) so paused products show here too.
     */
    public function index(Request $request): never
    {
        $page    = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(1, (int) $request->query('per_page', 12)));

        $result = $this->products->paginate($page, $perPage, [], false);

        $this->json([
            'data' => array_map(
                static fn (Product $product): array => $product->toArray(),
                $result['items']
            ),
            'meta' => [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $result['total'],
                'pages'    => (int) ceil($result['total'] / $perPage),
            ],
        ]);
    }

    /**
     * POST /api/admin/products — create a product, optionally with variants.
     *
     * Product + variants are inserted in ONE transaction: if any variant
     * insert fails, the whole creation rolls back. Duplicate SKU / size+color
     * combos are rejected.
     */
    public function store(Request $request): never
    {
        ProductService::assertProductBoundary($request->all());
        $name      = trim((string) $request->input('name', ''));
        $basePrice = (string) $request->input('base_price', '');
        $salePrice = trim((string) $request->input('sale_price', ''));
        $metaTitle = trim((string) $request->input('meta_title', ''));
        $metaDesc  = trim((string) $request->input('meta_description', ''));

        $errors = Validator::validate(
            [
                'name'       => $name,
                'base_price' => $basePrice,
                'sale_price' => $salePrice,
                'meta_title' => $metaTitle,
                'meta_description' => $metaDesc,
            ],
            [
                'name'       => ['required'],
                'base_price' => ['required'],
                'sale_price' => [],
                'meta_title' => ['required'],
                'meta_description' => ['required'],
            ]
        );

        // base_price is DECIMAL(10,2); accept up to two decimals, no sign.
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $basePrice)) {
            $errors['base_price'] = 'Base price must be a valid amount (max 2 decimals).';
        }

        if ($salePrice !== '' && !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $salePrice)) {
            $errors['sale_price'] = 'Sale price must be a valid amount (max 2 decimals).';
        }

        if ($salePrice !== '' && (float) $salePrice <= 0) {
            $errors['sale_price'] = 'Sale price must be greater than 0.';
        } elseif ($salePrice !== '' && (float) $salePrice >= (float) $basePrice) {
            $errors['sale_price'] = 'Sale price must be strictly less than base price.';
        }

        $categoryId = $request->input('category_id');
        if ($categoryId !== null && $categoryId !== '') {
            $categoryId = (int) $categoryId;
            if ($categoryId < 1) {
                $errors['category_id'] = 'Category must be a valid id.';
            } elseif (!$this->categories->exists($categoryId)) {
                $errors['category_id'] = 'Category does not exist.';
            }
        } else {
            $categoryId = null;
        }

        $isActiveInput = $request->input('is_active', 1);
        if (is_bool($isActiveInput)) {
            $isActive = $isActiveInput ? 1 : 0;
        } elseif (in_array((string) $isActiveInput, ['0', '1'], true)) {
            $isActive = (int) $isActiveInput;
        } else {
            $errors['is_active'] = 'is_active must be 0 or 1.';
            $isActive            = 1;
        }

        $description = $request->input('description');

        // --- Variants: each requires size/color/sku; price & stock optional. ---
        $variants         = [];
        $variantsInput    = $request->input('variants');
        $seenSkus         = [];
        $seenCombos       = [];
        if ($variantsInput !== null) {
            if (!is_array($variantsInput)) {
                $errors['variants'] = 'Variants must be an array.';
            } else {
                foreach ($variantsInput as $i => $raw) {
                    $v     = is_array($raw) ? $raw : [];
                    $size  = trim((string) ($v['size'] ?? ''));
                    $color = trim((string) ($v['color'] ?? ''));
                    $sku   = trim((string) ($v['sku'] ?? ''));

                    if ($size === '') {
                        $errors["variants.{$i}.size"] = 'Size is required.';
                    }
                    if ($color === '') {
                        $errors["variants.{$i}.color"] = 'Color is required.';
                    }
                    if ($sku === '') {
                        $errors["variants.{$i}.sku"] = 'SKU is required.';
                    } elseif (isset($seenSkus[$sku])) {
                        $errors["variants.{$i}.sku"] = 'Duplicate SKU within the same request.';
                    }
                    $seenSkus[$sku] = true;

                    $combo = "{$size}|{$color}";
                    if (isset($seenCombos[$combo])) {
                        $errors["variants.{$i}.color"] = 'Duplicate size/color combination within the same request.';
                    }
                    $seenCombos[$combo] = true;

                    $price = $v['price'] ?? null;
                    if ($price !== null && $price !== '' && !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', (string) $price)) {
                        $errors["variants.{$i}.price"] = 'Price must be a valid amount (max 2 decimals).';
                    }

                    $stock = 0;
                    if (isset($v['stock_quantity']) && $v['stock_quantity'] !== '') {
                        if (ctype_digit((string) $v['stock_quantity'])) {
                            $stock = (int) $v['stock_quantity'];
                        } else {
                            $errors["variants.{$i}.stock_quantity"] = 'Stock quantity must be a non-negative integer.';
                        }
                    }

                    $variants[] = [
                        'size'  => $size,
                        'color' => $color,
                        'sku'   => $sku,
                        'price' => $price === null || $price === '' ? null : (string) $price,
                        'stock' => $stock,
                    ];
                }
            }
        }

        if ($errors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $errors]);
        }

        // --- Slug: use the provided one, or auto-generate from name. ---
        $givenSlug = trim((string) ($request->input('slug') ?? ''));
        $baseSlug  = Slugger::make($givenSlug !== '' ? $givenSlug : $name);
        if (mb_strlen($baseSlug) > 180) {
            throw new ValidationException(['slug' => 'Slug must be at most 180 characters.']);
        }
        $slug      = $baseSlug;
        $n         = 2;
        while ($this->products->slugExists($slug)) {
            if ($givenSlug !== '') {
                throw new ConflictException('Slug already exists.');
            }
            $suffix = '-' . $n;
            $slug = rtrim(substr($baseSlug, 0, 180 - strlen($suffix)), '-') . $suffix;
            $n++;
        }

        // --- Product + variants in a single transaction. ---
        $pdo = Database::get();
        $pdo->beginTransaction();
        try {
            $productId = $this->products->create([
                'name'             => $name,
                'slug'             => $slug,
                'description'      => $description === null || $description === '' ? null : (string) $description,
                'base_price'       => $basePrice,
                'sale_price'       => $salePrice !== '' ? $salePrice : null,
                'category_id'      => $categoryId,
                'is_active'        => $isActive,
                'meta_title'       => $metaTitle,
                'meta_description' => $metaDesc,
            ]);

            foreach ($variants as $variant) {
                $this->variants->create(
                    $productId,
                    $variant['size'],
                    $variant['color'],
                    $variant['sku'],
                    $variant['price'],
                    $variant['stock']
                );
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
                // Duplicate SKU (uq_variant_sku) or size/color combo (uq_variant_combo).
                throw new ConflictException('A variant SKU or size/color combination already exists.');
            }
            throw $e;
        }

        $product = $this->products->findById($productId);
        $variantRows = array_map(
            static fn (Variant $variant): array => $variant->toArray(),
            $this->variants->listByProduct($productId)
        );

        $this->cache->clear();
        $this->json(['data' => array_merge($product->toArray(), ['variants' => $variantRows])], 201);
    }

    /**
     * PUT /api/admin/products/{id} — update product fields.
     *
     * Accepts a full or partial body; variants are deliberately NOT touched
     * here (adding/removing variants is a later refinement — see report).
     */
    public function update(Request $request, array $params): never
    {
        ProductService::assertProductBoundary($request->all());
        $id      = (int) ($params['id'] ?? 0);
        $product = $this->products->findById($id);
        if ($product === null) {
            $this->error('Product not found.', 404);
        }

        $errors  = [];
        $fields  = [];
        $body    = $request->all();

        if (isset($body['name'])) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                $errors['name'] = 'Name is required.';
            } else {
                $fields['name'] = $name;
            }
        }

        if (isset($body['slug'])) {
            $slug = Slugger::make((string) $body['slug'], Slugger::make($product->name));
            if ($slug === '') {
                $errors['slug'] = 'Slug is invalid.';
            } elseif (strlen($slug) > 180) {
                $errors['slug'] = 'Slug must be at most 180 characters.';
            } elseif ($this->products->slugExists($slug, $id)) {
                throw new ConflictException('Slug already exists.');
            } else {
                $fields['slug'] = $slug;
            }
        }

        if (array_key_exists('description', $body)) {
            $desc = $body['description'];
            $fields['description'] = $desc === null || $desc === '' ? null : (string) $desc;
        }

        if (isset($body['base_price'])) {
            $price = (string) $body['base_price'];
            if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $price)) {
                $errors['base_price'] = 'Base price must be a valid amount (max 2 decimals).';
            } else {
                $fields['base_price'] = $price;
            }
        }

        if (array_key_exists('sale_price', $body)) {
            $salePrice = trim((string) $body['sale_price']);
            if ($salePrice === '') {
                $fields['sale_price'] = null;
            } else {
                if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $salePrice)) {
                    $errors['sale_price'] = 'Sale price must be a valid amount (max 2 decimals).';
                } elseif ((float) $salePrice <= 0) {
                    $errors['sale_price'] = 'Sale price must be greater than 0.';
                } else {
                    // The repository validates the final merged pair while
                    // holding the product row lock, including base-only edits.
                    $fields['sale_price'] = $salePrice;
                }
            }
        }

        if (array_key_exists('category_id', $body)) {
            $cat = $body['category_id'];
            if ($cat === null || $cat === '') {
                $fields['category_id'] = null;
            } else {
                $cat = (int) $cat;
                if ($cat < 1) {
                    $errors['category_id'] = 'Category must be a valid id.';
                } elseif (!$this->categories->exists($cat)) {
                    $errors['category_id'] = 'Category does not exist.';
                } else {
                    $fields['category_id'] = $cat;
                }
            }
        }

        if (array_key_exists('is_active', $body)) {
            $active = $body['is_active'];
            if (is_bool($active)) {
                $fields['is_active'] = $active ? 1 : 0;
            } elseif (in_array((string) $active, ['0', '1'], true)) {
                $fields['is_active'] = (int) $active;
            } else {
                $errors['is_active'] = 'is_active must be 0 or 1.';
            }
        }

        foreach (['meta_title' => 'Meta title', 'meta_description' => 'Meta description'] as $key => $label) {
            $value = $body[$key] ?? null;
            if ($value !== null) {
                $value = trim((string) $value);
                if ($value === '') {
                    $errors[$key] = "{$label} is required.";
                } else {
                    $fields[$key] = $value;
                }
            }
        }

        if ($errors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $errors]);
        }

        $this->products->update($id, $fields);
        $this->cache->clear();

        $updated = $this->products->findById($id);
        $this->json(['data' => $updated->toArray()]);
    }

    /**
     * GET /api/admin/products/{id} — single product with variants and images
     * (admin view, includes paused products).
     */
    public function show(Request $request, array $params): never
    {
        $id      = (int) ($params['id'] ?? 0);
        $product = $this->products->findById($id);
        if ($product === null) {
            $this->error('Product not found.', 404);
        }

        $this->json([
            'data' => array_merge(
                $product->toArray(),
                [
                    'variants' => array_map(
                        static fn (Variant $v): array => $v->toArray(),
                        $this->variants->listByProduct($id)
                    ),
                    'images' => $this->images->listByProduct($id),
                ]
            ),
        ]);
    }

    /**
     * DELETE /api/admin/products/{id} — hard-delete, blocked when ordered.
     *
     * The schema's order_items -> product_variants FK is ON DELETE RESTRICT:
     * deleting a product whose variant has rows there would fail at the DB.
     * We check first and reject with 409 (deactivate instead). Otherwise the
     * hard delete is safe and cascades to variants / images.
     */
    public function destroy(Request $request, array $params): never
    {
        $id      = (int) ($params['id'] ?? 0);
        $product = $this->products->findById($id);
        if ($product === null) {
            $this->error('Product not found.', 404);
        }

        if ($this->variants->isOrdered($id)) {
            $this->error('Product has been ordered and cannot be deleted; deactivate it instead.', 409);
        }

        $this->products->delete($id);
        $this->cache->clear();
        $this->noContent();
    }

    /**
     * POST /api/admin/products/{id}/variants — add a variant to a product.
     */
    public function storeVariant(Request $request, array $params): never
    {
        ProductService::assertVariantBoundary($request->all());
        $productId = (int) ($params['id'] ?? 0);
        $product   = $this->products->findById($productId);
        if ($product === null) {
            $this->error('Product not found.', 404);
        }

        $size  = trim((string) $request->input('size', ''));
        $color = trim((string) $request->input('color', ''));
        $sku   = trim((string) $request->input('sku', ''));
        $price = $request->input('price');
        $price = $price === null || $price === '' ? null : (string) $price;
        $stock = $request->input('stock_quantity', 0);

        $errors = [];
        if ($size === '') {
            $errors['size'] = 'Size is required.';
        }
        if ($color === '') {
            $errors['color'] = 'Color is required.';
        }
        if ($sku === '') {
            $errors['sku'] = 'SKU is required.';
        }
        if ($price !== null && !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $price)) {
            $errors['price'] = 'Price must be a valid amount (max 2 decimals).';
        }
        if (!ctype_digit((string) $stock)) {
            $errors['stock_quantity'] = 'Stock quantity must be a non-negative integer.';
        }
        if ($errors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $errors]);
        }

        try {
            $id = $this->variants->create(
                $productId,
                $size,
                $color,
                $sku,
                $price,
                (int) $stock
            );
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                $this->error('A variant SKU or size/color combination already exists.', 409);
            }
            throw $e;
        }

        $this->cache->clear();
        $variant = $this->variants->findById($id);
        $this->json(['data' => $variant->toArray()], 201);
    }

    /**
     * PUT /api/admin/variants/{id} — update a variant.
     */
    public function updateVariant(Request $request, array $params): never
    {
        ProductService::assertVariantBoundary($request->all(), '', true);
        $id      = (int) ($params['id'] ?? 0);
        $variant = $this->variants->findById($id);
        if ($variant === null) {
            $this->error('Variant not found.', 404);
        }

        $body   = $request->all();
        $fields = [];
        $errors = [];

        if (array_key_exists('size', $body)) {
            $size = trim((string) $body['size']);
            if ($size === '') {
                $errors['size'] = 'Size is required.';
            } else {
                $fields['size'] = $size;
            }
        }
        if (array_key_exists('color', $body)) {
            $color = trim((string) $body['color']);
            if ($color === '') {
                $errors['color'] = 'Color is required.';
            } else {
                $fields['color'] = $color;
            }
        }
        if (array_key_exists('sku', $body)) {
            $sku = trim((string) $body['sku']);
            if ($sku === '') {
                $errors['sku'] = 'SKU is required.';
            } else {
                $fields['sku'] = $sku;
            }
        }
        if (array_key_exists('price', $body)) {
            $price = $body['price'];
            if ($price === null || $price === '') {
                $fields['price'] = null;
            } elseif (!preg_match('/^\d{1,8}(\.\d{1,2})?$/D', (string) $price)) {
                $errors['price'] = 'Price must be a valid amount (max 2 decimals).';
            } else {
                $fields['price'] = (string) $price;
            }
        }
        if (array_key_exists('stock_quantity', $body)) {
            $stock = $body['stock_quantity'];
            if ($stock === '' || $stock === null) {
                $fields['stock_quantity'] = 0;
            } elseif (!ctype_digit((string) $stock)) {
                $errors['stock_quantity'] = 'Stock quantity must be a non-negative integer.';
            } else {
                $fields['stock_quantity'] = (int) $stock;
            }
        }

        if ($errors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $errors]);
        }
        if ($fields === []) {
            $this->error('Validation failed.', 422, ['errors' => ['_general' => 'No fields to update.']]);
        }

        try {
            $this->variants->update($id, $fields,
                array_key_exists('stock_quantity', $fields) ? (int) $body['expected_stock_quantity'] : null);
        } catch (ConflictException $e) {
            $latest = $this->variants->findById($id);
            if ($latest === null) {
                $this->error('Variant not found.', 404);
            }
            $this->error($e->getMessage(), 409, ['code' => 'stock_changed', 'current_stock_quantity' => $latest->stockQuantity]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                $this->error('A variant SKU or size/color combination already exists.', 409);
            }
            throw $e;
        }

        $this->cache->clear();
        $updated = $this->variants->findById($id);
        $this->json(['data' => $updated->toArray()]);
    }

    /**
     * DELETE /api/admin/variants/{id} — delete a variant.
     */
    public function destroyVariant(Request $request, array $params): never
    {
        $id      = (int) ($params['id'] ?? 0);
        $variant = $this->variants->findById($id);
        if ($variant === null) {
            $this->error('Variant not found.', 404);
        }

        // Prevent deleting ordered variants (ON DELETE RESTRICT).
        $stmt = Database::get()->prepare(
            'SELECT 1 FROM order_items WHERE product_variant_id = :id LIMIT 1'
        );
        $stmt->bindValue(':id', $id, \PDO::PARAM_INT);
        $stmt->execute();
        if ($stmt->fetchColumn() !== false) {
            $this->error('Variant has been ordered and cannot be deleted.', 409);
        }

        $this->variants->delete($id);
        $this->cache->clear();
        $this->noContent();
    }

    /**
     * POST /api/admin/products/{id}/images — upload multiple images to Cloudinary.
     *
     * Accepts multipart form data with an `images[]` field. Each file is
     * validated as a REAL image by inspecting its content (getimagesize), not
     * by extension or client-declared MIME. Only the Cloudinary secure URL is
     * stored in product_images (spec section 4). First upload becomes the main
     * image when the product has none yet; is_main (index) / sort_order[] may
     * be provided in the multipart body to override defaults.
     */
    public function attachLibraryImages(Request $request, array $params): never
    {
        $id = (int) ($params['id'] ?? 0);
        if ($this->products->findById($id) === null) $this->error('Product not found.', 404);
        $ids = $request->input('public_ids');
        if (!is_array($ids)) $this->error('Choose images from the library.', 422);
        try {
            $assets = (new CloudinaryService())->resolveImages($ids);
        } catch (ValidationException $e) {
            $this->error($e->getMessage(), 422, ['errors' => $e->errors()]);
        } catch (\Throwable) {
            $this->error('The image library is unavailable. Please try again.', 502);
        }
        $db = Database::get();
        try {
            $db->beginTransaction();
            if ($this->products->findById($id, true) === null) throw new RuntimeException('Product no longer exists.');
            $rows = $this->images->listByProduct($id);
            $urls = array_column($rows, 'image_url');
            $new = array_values(array_filter($assets, static fn ($asset) => !in_array($asset['image_url'], $urls, true)));
            $base = $rows === [] ? 0 : max(array_column($rows, 'sort_order'));
            $sorts = \App\Services\ImageSortOrder::resolve(null, count($new), (int) $base);
            $hasMain = in_array(1, array_map('intval', array_column($rows, 'is_main')), true);
            foreach ($new as $i => $asset) {
                $main = !$hasMain && $i === 0 ? 1 : 0;
                $imageId = $this->images->create($id, $asset['image_url'], $main, $sorts[$i]);
                $rows[] = ['id' => $imageId, 'image_url' => $asset['image_url'], 'is_main' => $main, 'sort_order' => $sorts[$i]];
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            // These assets predate this request and must never be compensated/deleted.
            if ($e instanceof ValidationException) $this->error($e->getMessage(), 422, ['errors' => $e->errors()]);
            $this->error('Images could not be attached. Please retry.', 500);
        }
        $this->cache->clear();
        $this->json(['data' => ['product_id' => $id, 'images' => $rows]], 200);
    }

    public function uploadImages(Request $request, array $params): never
    {
        $id      = (int) ($params['id'] ?? 0);
        $product = $this->products->findById($id);
        if ($product === null) {
            $this->error('Product not found.', 404);
        }

        $files = $request->files('images');
        if ($files === []) {
            $this->error('Validation failed.', 422, ['errors' => ['images' => 'At least one image is required.']]);
        }

        $mimeMap   = [
            IMAGETYPE_GIF  => 'image/gif',
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG  => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
        ];
        $maxBytes  = 5 * 1024 * 1024;
        $errors    = [];
        $valid     = [];
        foreach ($files as $i => $file) {
            if ($file['error'] !== UPLOAD_ERR_OK || $file['tmp_name'] === '' || !is_file($file['tmp_name'])) {
                $errors["images.{$i}"] = 'Upload failed.';
                continue;
            }
            if ($file['size'] <= 0 || $file['size'] > $maxBytes) {
                $errors["images.{$i}"] = 'Image size must be larger than 0 bytes and at most 5 MB.';
                continue;
            }
            $info = @getimagesize($file['tmp_name']);
            $mime = ($info !== false && isset($mimeMap[$info[2]])) ? $mimeMap[$info[2]] : null;
            if ($mime === null) {
                $errors["images.{$i}"] = 'Image must be a valid JPEG, PNG, WebP or GIF file.';
                continue;
            }
            $valid[] = $file;
        }
        if ($errors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $errors]);
        }

        // Reject invalid orders and a known default overflow before uploading.
        // Recheck the base under the product lock after upload because another
        // request can add images between this snapshot and the transaction.
        $this->validateStringFields($request, ['is_main'], true);
        $preflightRows = $this->images->listByProduct($id);
        $preflightBase = 0;
        foreach ($preflightRows as $row) {
            $preflightBase = max($preflightBase, (int) $row['sort_order']);
        }
        \App\Services\ImageSortOrder::resolve($request->query('sort_order'), count($valid), $preflightBase);

        // Upload every validated image before the short database transaction.
        // Keep each public id so a failed batch can be compensated.
        $cloudinary = new CloudinaryService();
        $assets     = [];
        try {
            foreach ($valid as $file) {
                $assets[] = $cloudinary->uploadAsset($file['tmp_name']);
            }
        } catch (RuntimeException $e) {
            foreach ($assets as $asset) {
                $cloudinary->delete($asset['public_id']);
            }
            \App\Core\ErrorLogger::logEvent('warning', 'Cloudinary upload failed.', null, [
                'provider' => 'cloudinary',
                'exception' => $e::class,
            ]);
            $this->error('Image upload is unavailable. Check the API connection and try again.', 502);
        }

        $db = null;
        try {
            $db = Database::get();
            $db->beginTransaction();
            // Serialize main-image selection per product before reading images.
            if ($this->products->findById($id, true) === null) {
                throw new RuntimeException('Product no longer exists.');
            }

            $existingRows = $this->images->listByProduct($id);
            $baseSort = 0;
            foreach ($existingRows as $row) {
                $baseSort = max($baseSort, (int) $row['sort_order']);
            }
            $sorts = \App\Services\ImageSortOrder::resolve($request->query('sort_order'), count($assets), $baseSort);
            $existingCount = count($existingRows);
            $mainRequested = $request->query('is_main');
            $targetMain = null;
            if ($mainRequested !== null && $mainRequested !== '') {
                if (is_numeric($mainRequested)) {
                    $targetMain = (int) $mainRequested;
                } elseif (in_array((string) $mainRequested, ['1', 'true', 'on', 'yes'], true)) {
                    $targetMain = 0;
                }
            } elseif ($existingCount === 0) {
                $targetMain = 0;
            }

            if ($targetMain !== null && $targetMain >= 0 && $targetMain < count($assets)) {
                $this->images->clearMain($id);
            }

            $inserted = [];
            foreach ($assets as $i => $asset) {
                $sort = $sorts[$i];
                $isMain = ($targetMain !== null && $targetMain === $i) ? 1 : 0;
                $imageId = $this->images->create($id, $asset['url'], $isMain, $sort);
                $inserted[] = ['id' => $imageId, 'image_url' => $asset['url'], 'is_main' => $isMain, 'sort_order' => $sort];
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db instanceof PDO && $db->inTransaction()) {
                $db->rollBack();
            }
            foreach ($assets as $asset) {
                $cloudinary->delete($asset['public_id']);
            }
            if ($e instanceof ValidationException) {
                $this->error($e->getMessage(), 422, ['errors' => $e->errors()]);
            }
            $this->error('Image upload could not be saved. Please retry.', 500);
        }

        $this->cache->clear();
        $this->json(['data' => ['product_id' => $id, 'images' => $inserted]], 201);
    }

}
