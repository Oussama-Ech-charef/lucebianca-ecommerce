<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Validator;
use App\Repositories\ProductRepository;
use App\Repositories\ReviewRepository;
use App\Services\ReviewCursor;

/**
 * ReviewController — public review submission.
 */
final class ReviewController extends Controller
{
    private ReviewRepository $reviews;
    private ProductRepository $products;

    public function __construct()
    {
        $this->reviews = new ReviewRepository();
        $this->products = new ProductRepository();
    }

    /** GET /api/products/{slug}/reviews — bounded approved review page. */
    public function index(Request $request, array $params): never
    {
        $product = $this->products->findActiveBySlug($params['slug'] ?? '');
        if ($product === null) $this->error('Product not found.', 404);
        $cursor = $request->query('before');
        if ($cursor !== null && !is_string($cursor)) {
            $this->error('Validation failed.', 422, ['errors' => ['before' => 'Invalid review cursor.']]);
        }
        $page = $this->reviews->getApprovedPage($product->id, $cursor === null ? null : ReviewCursor::decode($cursor));
        $this->json(['data' => $page['items'], 'meta' => ['next_cursor' => $page['next_cursor']]]);
    }

    /**
     * POST /api/products/{slug}/reviews — submit a review (requires auth).
     */
    public function store(Request $request, array $params): never
    {
        $slug = $params['slug'] ?? '';
        $product = $this->products->findActiveBySlug($slug);

        if ($product === null) {
            $this->error('Product not found.', 404);
        }

        // Require authentication
        $token = $request->bearerToken();
        if ($token === null) {
            $this->error('Authentication required to submit a review.', 401);
        }

        try {
            $claims = Auth::verify($token);
        } catch (\RuntimeException) {
            $this->error('Invalid or expired token.', 401);
        }

        if (($claims['role'] ?? '') !== 'user') {
            $this->error('Only customers can submit reviews.', 403);
        }
        try {
            Auth::assertCustomerSession($claims);
        } catch (\App\Core\InvalidCredentialsException) {
            $this->error('Your session has ended. Please sign in again.', 401);
        }

        $userId = (int) $claims['sub'];
        // Email-verification policy (enforced server-side): only verified
        // accounts may publish reviews. Google accounts are verified at
        // creation; password accounts must complete /verify-email first.
        $userRepo = new \App\Repositories\UserRepository();
        $author = $userRepo->findById($userId);
        if ($author === null) {
            $this->error('Account not found.', 404);
        }
        if (!$author->emailVerified) {
            $this->error('Please verify your email before submitting a review.', 403);
        }
        $rating = $request->input('rating');
        $commentErrors = Validator::validate(['comment' => $request->input('comment')], ['comment' => ['string', ['max_bytes', 65535]]]);
        if ($commentErrors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $commentErrors]);
        }
        $comment = trim((string) $request->input('comment', ''));

        $errors = Validator::validate(
            ['rating' => $rating],
            ['rating' => ['required']]
        );

        if (!Validator::nonNegativeIntegerBetween($rating, 1, 5)) {
            $errors['rating'] = 'Rating must be a whole number between 1 and 5.';
        }

        if ($errors !== []) {
            $this->error('Validation failed.', 422, ['errors' => $errors]);
        }

        try {
            $reviewId = $this->reviews->createWithQuota($product->id, $userId, (int) $rating, $comment !== '' ? $comment : null);
        } catch (\App\Core\RateLimitException $e) {
            header('Retry-After: ' . $e->retryAfter);
            $this->error($e->getMessage(), 429, ['retry_after' => $e->retryAfter]);
        }

        $this->json([
            'data' => [
                'id' => $reviewId,
                'message' => 'Review submitted successfully. It will appear after admin approval.',
            ],
        ], 201);
    }
}
