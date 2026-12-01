<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\ConflictException;
use App\Core\Cache;
use App\Core\ErrorLogger;
use App\Core\Request;
use App\Core\Slugger;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Repositories\CategoryRepository;

/**
 * CategoriesController — admin category management (CRUD).
 */
final class CategoriesController extends Controller
{
    private CategoryRepository $categories;

    public function __construct()
    {
        $this->categories = new CategoryRepository();
    }

    /**
     * GET /api/admin/categories — all categories.
     */
    public function index(Request $request): never
    {
        $categories = $this->categories->all();

        $this->json([
            'data' => array_map(
                static fn ($category): array => $category->toArray(),
                $categories
            ),
        ]);
    }

    /**
     * POST /api/admin/categories — create a category.
     */
    public function store(Request $request): never
    {
        $typeErrors = Validator::validate(
            ['name' => $request->input('name'), 'slug' => $request->input('slug')],
            ['name' => ['string', ['max_chars', 100]], 'slug' => ['string', ['max_chars', 120]]]
        );
        if ($typeErrors !== []) {
            throw new ValidationException($typeErrors);
        }
        $name = trim((string) $request->input('name', ''));

        $errors = Validator::validate(
            ['name' => $name],
            ['name' => ['required']]
        );

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $givenSlug = trim((string) ($request->input('slug') ?? ''));
        $baseSlug = Slugger::make($givenSlug !== '' ? $givenSlug : $name);
        if (strlen($baseSlug) > 120) {
            throw new ValidationException(['slug' => 'Generated slug must be at most 120 characters.']);
        }
        $slug = $baseSlug;
        $n = 2;

        try {
            while ($this->categories->slugExists($slug)) {
                if ($givenSlug !== '') {
                    throw new ConflictException('Slug already exists.');
                }
                $slug = "{$baseSlug}-{$n}";
                if (strlen($slug) > 120) {
                    throw new ValidationException(['slug' => 'Generated slug must be at most 120 characters.']);
                }
                $n++;
            }

            $id = $this->categories->create($name, $slug);
        } catch (ConflictException $e) {
            $this->error($e->getMessage(), 409);
        }
        $category = $this->categories->findById($id);

        $this->json(['data' => $category->toArray()], 201);
    }

    /**
     * PUT /api/admin/categories/{id} — update a category.
     */
    public function update(Request $request, array $params): never
    {
        $id = (int) ($params['id'] ?? 0);
        $category = $this->categories->findById($id);

        if ($category === null) {
            $this->error('Category not found.', 404);
        }

        $errors = [];
        $fields = [];
        $body = $request->all();
        $typeErrors = Validator::validate($body, ['name' => ['string', ['max_chars', 100]], 'slug' => ['string', ['max_chars', 120]]]);
        if ($typeErrors !== []) {
            throw new ValidationException($typeErrors);
        }

        if (isset($body['name'])) {
            $name = trim((string) $body['name']);
            if ($name === '') {
                $errors['name'] = 'Name is required.';
            } else {
                $fields['name'] = $name;
            }
        }

        if (isset($body['slug'])) {
            $slug = Slugger::make((string) $body['slug'], Slugger::make($category->name));
            if ($slug === '' || strlen($slug) > 120) {
                $errors['slug'] = 'Slug is invalid.';
            } elseif ($this->categories->slugExists($slug, $id)) {
                $this->error('Slug already exists.', 409);
            } else {
                $fields['slug'] = $slug;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $this->categories->update($id, $fields);
        if ($fields !== []) {
            $this->invalidateCatalogCache();
        }
        $updated = $this->categories->findById($id);

        $this->json(['data' => $updated->toArray()]);
    }

    /**
     * DELETE /api/admin/categories/{id} — delete a category.
     *
     * Products in this category will have category_id set to NULL
     * (ON DELETE SET NULL in schema).
     */
    public function destroy(Request $request, array $params): never
    {
        $id = (int) ($params['id'] ?? 0);
        $category = $this->categories->findById($id);

        if ($category === null) {
            $this->error('Category not found.', 404);
        }

        $this->categories->delete($id);
        $this->invalidateCatalogCache();
        $this->noContent();
    }

    private function invalidateCatalogCache(): void
    {
        try {
            (new Cache())->clear();
        } catch (\Throwable) {
            // A successful category mutation must not be reported as failed
            // simply because local cache storage is unavailable.
            ErrorLogger::logEvent('warning', 'Category catalog cache invalidation failed');
        }
    }
}
