"use client";

import { useRef, useState } from "react";

import { ApiError, api, fetchCsrfToken } from "@/lib/api";
import { useCustomerSession } from "@/lib/customer-auth";
import { customerRequest } from "@/lib/customer-request";

type ReviewItem = {
  id: number;
  rating: number;
  comment: string | null;
  created_at: string;
  user_name: string | null;
};

interface Props {
  slug: string;
  reviews: ReviewItem[];
  averageRating: number | null;
  reviewsMeta?: { total: number; next_cursor: string | null };
}

function StarRating({ rating, size = "text-lg" }: { rating: number; size?: string }) {
  return (
    <div
      className="flex items-center"
      role="img"
      aria-label={`Rated ${rating} out of 5 stars`}
    >
      {Array.from({ length: 5 }).map((_, i) => (
        <span
          key={i}
          aria-hidden="true"
          className={`${size} ${
            i < rating ? "text-amber-500" : "text-neutral-300"
          }`}
        >
          ★
        </span>
      ))}
      <span className={`ml-2 ${size} text-neutral-600`} aria-hidden="true">
        {rating}/5
      </span>
    </div>
  );
}

/**
 * Customer reviews section for the product page.
 *
 * Initial reviews come from the dynamically rendered, no-store product detail.
 * New submissions remain hidden until moderation; a subsequent page request
 * fetches fresh product data, including newly approved reviews.
 */
export default function ProductReviews({ slug, reviews: initialReviews, averageRating, reviewsMeta }: Props) {
  const [reviews, setReviews] = useState(initialReviews);
  const [nextCursor, setNextCursor] = useState(reviewsMeta?.next_cursor ?? null);
  const [loadingMore, setLoadingMore] = useState(false);
  const [pageError, setPageError] = useState<string | null>(null);
  const pageGuard = useRef(false);
  const [showForm, setShowForm] = useState(false);
  const [rating, setRating] = useState(5);
  const [comment, setComment] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [success, setSuccess] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  // Reactive session: server render and the client's hydration pass both see
  // null (getServerSnapshot), so the first markup matches everywhere; the
  // signed-in button appears on the post-hydration re-render.
  const token = useCustomerSession()?.token ?? null;

  async function loadMore() {
    if (!nextCursor || pageGuard.current) return;
    pageGuard.current = true;
    setLoadingMore(true);
    setPageError(null);
    try {
      const response = await api<{ data: ReviewItem[]; meta: { next_cursor: string | null } }>(
        `/api/products/${encodeURIComponent(slug)}/reviews?before=${encodeURIComponent(nextCursor)}`,
        { cache: "no-store" },
      );
      setReviews((current) => {
        const existing = new Set(current.map((review) => review.id));
        return [...current, ...response.data.filter((review) => !existing.has(review.id))];
      });
      setNextCursor(response.meta.next_cursor);
    } catch {
      setPageError("Could not load more reviews. Please try again.");
    } finally {
      pageGuard.current = false;
      setLoadingMore(false);
    }
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault();
    setError(null);
    setSuccess(false);
    setSubmitting(true);

    try {
      // CsrfMiddleware requires a fresh token from GET /api/csrf-token,
      // sent back in the X-CSRF-Token header on the POST.
      const csrfToken = await fetchCsrfToken();
      await customerRequest<{ data: { id: number; message: string } }>(
        `/api/products/${encodeURIComponent(slug)}/reviews`,
        {
          method: "POST",
          token: token ?? undefined,
          headers: { "X-CSRF-Token": csrfToken },
          body: { rating, comment },
        },
      );

      // Reviews are moderated (admin approval), so there is nothing to
      // refresh on the page yet — confirm and close the form instead.
      setRating(5);
      setComment("");
      setShowForm(false);
      setSuccess(true);
    } catch (err) {
      setError(err instanceof ApiError ? err.message : "Failed to submit review");
    } finally {
      setSubmitting(false);
    }
  }

  const hasReviews = reviews.length > 0;

  return (
    <section className="mt-12 border-t border-neutral-200 pt-10">
      <h2 className="font-serif text-2xl">Customer Reviews</h2>

      {/* Average Rating */}
      <div className="mt-4 flex items-center gap-4">
          <>
            <StarRating rating={Math.round(Number(averageRating ?? 0))} size="text-2xl" />
            <span className="text-sm text-neutral-600">
              {hasReviews
                ? `${reviewsMeta?.total ?? reviews.length} ${(reviewsMeta?.total ?? reviews.length) === 1 ? "review" : "reviews"}`
                : "No reviews yet"}
            </span>
          </>
      </div>

      {/* Write Review Button */}
      <div className="mt-6">
        {token ? (
          <button
            onClick={() => setShowForm(!showForm)}
            className="text-sm font-medium text-neutral-900 hover:underline"
          >
            {showForm ? "Cancel" : "Write a review"}
          </button>
        ) : (
          <p className="text-sm text-neutral-500">
            Please sign in to write a review
          </p>
        )}
      </div>

      {/* Review Form */}
      {showForm && (
        <form onSubmit={handleSubmit} className="mt-6 space-y-4 rounded-lg border border-neutral-200 p-6">
          {error && (
            <div id="review-form-error" role="alert" className="rounded bg-red-50 p-3 text-sm text-red-700">
              {error}
            </div>
          )}

          <div>
            <span id="review-rating-label" className="mb-2 block text-sm font-medium text-neutral-700">
              Rating
            </span>
            <div
              role="radiogroup"
              aria-labelledby="review-rating-label"
              aria-required="true"
              className="flex gap-2"
              onKeyDown={(e) => {
                if (e.key === "ArrowRight" || e.key === "ArrowUp") {
                  e.preventDefault();
                  setRating((r) => Math.min(5, r + 1));
                } else if (e.key === "ArrowLeft" || e.key === "ArrowDown") {
                  e.preventDefault();
                  setRating((r) => Math.max(1, r - 1));
                }
              }}
            >
              {[1, 2, 3, 4, 5].map((star) => (
                <button
                  key={star}
                  type="button"
                  role="radio"
                  aria-checked={star === rating}
                  aria-label={`Rate ${star} star${star === 1 ? "" : "s"}${star === rating ? " (selected)" : ""}`}
                  onClick={() => setRating(star)}
                  className="rounded text-3xl transition-transform hover:scale-110 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2"
                >
                  <span aria-hidden="true" className={star <= rating ? "text-amber-500" : "text-neutral-300"}>
                    ★
                  </span>
                </button>
              ))}
            </div>
            <p className="mt-1 text-xs text-neutral-500" aria-live="polite">
              Selected: {rating} out of 5
            </p>
          </div>

          <div>
            <label htmlFor="review-comment" className="mb-2 block text-sm font-medium text-neutral-700">
              Comment
            </label>
            <textarea
              id="review-comment"
              rows={4}
              value={comment}
              onChange={(e) => setComment(e.target.value)}
              placeholder="Share your thoughts about this product..."
              aria-describedby={error ? "review-form-error" : undefined}
              className="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm focus:border-neutral-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-1"
            />
          </div>

          <button
            type="submit"
            disabled={submitting}
            className="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700 disabled:opacity-50"
          >
            {submitting ? "Submitting..." : "Submit Review"}
          </button>
        </form>
      )}

      {success && (
        <p className="mt-4 text-sm text-green-700">
          Thank you! Your review was submitted and will appear once approved.
        </p>
      )}

      {/* Reviews List */}
      {hasReviews && (
        <div className="mt-8 space-y-6">
          {reviews.map((review) => (
            <div key={review.id} className="rounded-lg border border-neutral-200 p-4">
              <div className="flex items-center justify-between">
                <StarRating rating={review.rating} />
                <span className="text-xs text-neutral-500">
                  {new Date(review.created_at).toLocaleDateString()}
                </span>
              </div>
              {review.user_name && (
                <p className="mt-2 text-sm font-medium text-neutral-900">
                  {review.user_name}
                </p>
              )}
              {review.comment && (
                <p className="mt-2 text-sm text-neutral-700">{review.comment}</p>
              )}
            </div>
          ))}
        </div>
      )}
      {pageError ? <p role="alert" className="mt-4 text-sm text-red-700">{pageError}</p> : null}
      {nextCursor ? (
        <button type="button" onClick={() => void loadMore()} disabled={loadingMore}
          className="mt-6 rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium text-neutral-900 disabled:opacity-50">
          {loadingMore ? "Loading reviews…" : "Load more reviews"}
        </button>
      ) : null}
    </section>
  );
}
