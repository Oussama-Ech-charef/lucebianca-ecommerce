"use client";

import { useActionDialog } from "@/components/action-dialog";
import { useBulkDelete, BulkToolbar, BulkCheckbox } from "@/components/bulk-delete";

import { useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import {
  adminRequest,
  clearAdminSession,
  getAdminSession,
} from "@/lib/admin";
import { useModalDialog } from "@/lib/use-modal-dialog";

type Review = {
  id: number;
  product_id: number;
  product_name: string;
  product_slug: string;
  user_id: number | null;
  user_name: string | null;
  rating: number;
  comment: string | null;
  is_approved: number;
  created_at: string;
};

type ReviewsResponse = {
  data: Review[];
  meta: {
    page: number;
    per_page: number;
    total: number;
    pages: number;
  };
};

export default function ReviewsClient() {
  const { confirmAction } = useActionDialog();
  const router = useRouter();
  const [reviews, setReviews] = useState<Review[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [meta, setMeta] = useState<ReviewsResponse["meta"] | null>(null);
  const [filter, setFilter] = useState<"all" | "pending" | "approved">("pending");
  const [viewReview, setViewReview] = useState<Review | null>(null);

  const sessionExpired = useCallback(() => {
    setError("Your session has expired. Please sign in again.");
    clearAdminSession();
    router.replace("/admin/login");
  }, [router]);

  // Bumped by mutation handlers to refetch with the same page/filter.
  const [reloadKey, setReloadKey] = useState(0);
  const bulk = useBulkDelete({ scope: `${filter}-${page}`, label: "reviews", path: "/api/admin/reviews",
    items: reviews.map((review) => ({ id: review.id, label: `#${review.id} · ${review.product_name} · ${review.user_name ?? "Customer"}` })),
    onFinished: () => setReloadKey((key) => key + 1) });

  const isViewOpen = viewReview !== null;
  const reviewContainerRef = useRef<HTMLDivElement | null>(null);
  const reviewDialogRef = useRef<HTMLDivElement | null>(null);

  useModalDialog<HTMLDivElement>({
    open: isViewOpen,
    onClose: closeView,
    containerRef: reviewContainerRef,
    dialogRef: reviewDialogRef,
  });
  function openView(review: Review) {
    setViewReview(review);
  }
  function closeView() {
    setViewReview(null);
  }

  // Data loads inline in the effect with state updates confined to promise
  // continuations (react-hooks/set-state-in-effect). A missing session here
  // needs no local handling — the admin shell already redirects to login.
  useEffect(() => {
    const session = getAdminSession();
    if (session === null) {
      // No local handling: the admin shell redirects logged-out admins.
      return;
    }
    let cancelled = false;

    const statusParam = filter === "all" ? "" : `&status=${filter}`;
    adminRequest(`/api/admin/reviews?page=${page}&per_page=20${statusParam}`, session)
      .then(async (response) => {
        if (cancelled) return;
        if (response.status === 401) {
          sessionExpired();
          return;
        }
        if (!response.ok) {
          throw new Error("Failed to fetch reviews");
        }
        const result: ReviewsResponse = await response.json();
        setReviews(result.data);
        setMeta(result.meta);
        setError(null);
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : "Failed to load reviews");
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [page, filter, reloadKey, sessionExpired]);

  function requireSession() {
    const session = getAdminSession();
    if (session === null) {
      clearAdminSession();
      router.replace("/admin/login");
      return null;
    }
    return session;
  }

  async function approveReview(id: number) {
    const session = requireSession();
    if (session === null) return;

    try {
      const response = await adminRequest(
        `/api/admin/reviews/${id}/approve`,
        session,
        { method: "PUT" },
      );

      if (response.status === 401) {
        clearAdminSession();
        router.replace("/admin/login");
        return;
      }

      if (response.ok) {
        setReloadKey((key) => key + 1);
      }
    } catch (err) {
      console.error("Failed to approve review", err);
    }
  }

  async function rejectReview(id: number) {
    const session = requireSession();
    if (session === null) return;

    try {
      const response = await adminRequest(
        `/api/admin/reviews/${id}/reject`,
        session,
        { method: "PUT" },
      );

      if (response.status === 401) {
        clearAdminSession();
        router.replace("/admin/login");
        return;
      }

      if (response.ok) {
        setReloadKey((key) => key + 1);
      }
    } catch (err) {
      console.error("Failed to reject review", err);
    }
  }

  async function deleteReview(id: number) {
    if (!(await confirmAction("Delete this review permanently?"))) return;

    const session = requireSession();
    if (session === null) return;

    try {
      const response = await adminRequest(`/api/admin/reviews/${id}`, session, {
        method: "DELETE",
      });

      if (response.status === 401) {
        clearAdminSession();
        router.replace("/admin/login");
        return;
      }

      if (response.ok) {
        setReloadKey((key) => key + 1);
      }
    } catch (err) {
      console.error("Failed to delete review", err);
    }
  }

  if (loading) {
    return (
      <div className="p-6">
        <p className="text-sm text-neutral-500">Loading reviews...</p>
      </div>
    );
  }

  if (error) {
    return (
      <div className="p-6">
        <p className="text-sm text-red-600">{error}</p>
      </div>
    );
  }

  return (
    <div className="p-6">
      <h1 className="mb-6 text-2xl font-semibold">Reviews</h1>

      <BulkToolbar bulk={bulk} mobileClass="" />

      <div className="mb-4 flex gap-2">
        <button
          onClick={() => { setFilter("pending"); setPage(1); }}
          className={`rounded px-4 py-2 text-sm font-medium ${
            filter === "pending"
              ? "bg-neutral-900 text-white"
              : "bg-neutral-100 hover:bg-neutral-200"
          }`}
        >
          Pending
        </button>
        <button
          onClick={() => { setFilter("approved"); setPage(1); }}
          className={`rounded px-4 py-2 text-sm font-medium ${
            filter === "approved"
              ? "bg-neutral-900 text-white"
              : "bg-neutral-100 hover:bg-neutral-200"
          }`}
        >
          Approved
        </button>
        <button
          onClick={() => { setFilter("all"); setPage(1); }}
          className={`rounded px-4 py-2 text-sm font-medium ${
            filter === "all"
              ? "bg-neutral-900 text-white"
              : "bg-neutral-100 hover:bg-neutral-200"
          }`}
        >
          All
        </button>
      </div>

      {reviews.length === 0 ? (
        <p className="text-sm text-neutral-500">No reviews found.</p>
      ) : (
        <>
          <div className="space-y-4">
            {reviews.map((review) => (
              <div
                key={review.id}
                className="rounded-lg border border-neutral-200 p-4"
              >
                <div className="mb-2 flex items-start justify-between">
                  <BulkCheckbox bulk={bulk} id={review.id} label={`review #${review.id} for ${review.product_name}`} />
                  <div>
                    <p className="font-medium">{review.product_name}</p>
                    <p className="text-sm text-neutral-600">
                      By {review.user_name || "Guest"} •{" "}
                      {new Date(review.created_at).toLocaleDateString()}
                    </p>
                  </div>
                  <span
                    className={`inline-block rounded px-2 py-1 text-xs font-medium ${
                      review.is_approved === 1
                        ? "bg-green-100 text-green-700"
                        : "bg-amber-100 text-amber-700"
                    }`}
                  >
                    {review.is_approved === 1 ? "Approved" : "Pending"}
                  </span>
                </div>

                <div className="mb-3 flex items-center gap-1">
                  {Array.from({ length: 5 }).map((_, i) => (
                    <span
                      key={i}
                      className={`text-lg ${
                        i < review.rating ? "text-amber-500" : "text-neutral-300"
                      }`}
                    >
                      ★
                    </span>
                  ))}
                  <span className="ml-2 text-sm text-neutral-600">
                    {review.rating}/5
                  </span>
                </div>

                {review.comment && (
                  <p className="mb-3 text-sm text-neutral-700">{review.comment}</p>
                )}

                <div className="flex flex-wrap gap-3">
                  <button
                    onClick={() => openView(review)}
                    className="text-sm text-neutral-600 hover:underline"
                  >
                    View
                  </button>
                  {review.is_approved === 0 && (
                    <button
                      onClick={() => approveReview(review.id)}
                      className="text-sm text-green-600 hover:underline"
                    >
                      Approve
                    </button>
                  )}
                  {review.is_approved === 1 && (
                    <button
                      onClick={() => rejectReview(review.id)}
                      className="text-sm text-amber-600 hover:underline"
                    >
                      Reject
                    </button>
                  )}
                  <button
                    onClick={() => deleteReview(review.id)}
                    className="text-sm text-red-600 hover:underline"
                  >
                    Delete
                  </button>
                </div>
              </div>
            ))}
          </div>

          {meta && meta.pages > 1 && (
            <div className="mt-4 flex items-center justify-between">
              <p className="text-sm text-neutral-600">
                Page {meta.page} of {meta.pages} ({meta.total} total)
              </p>
              <div className="flex gap-2">
                <button
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  disabled={page === 1}
                  className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                >
                  Previous
                </button>
                <button
                  onClick={() => setPage((p) => Math.min(meta.pages, p + 1))}
                  disabled={page === meta.pages}
                  className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                >
                  Next
                </button>
              </div>
            </div>
          )}
        </>
      )}

      {isViewOpen && viewReview && (
        <div
          ref={reviewContainerRef}
          className="fixed inset-0 z-50 flex items-center justify-center p-4"
        >
          <button
            type="button"
            aria-label="Close review details"
            aria-hidden="true"
            tabIndex={-1}
            onClick={closeView}
            className="absolute inset-0 bg-black/40"
          />
          <div
            ref={reviewDialogRef}
            role="dialog"
            aria-modal="true"
            aria-labelledby="review-dialog-title"
            tabIndex={-1}
            className="relative max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-6 shadow-xl"
          >
            <div className="flex items-start justify-between gap-4">
              <div>
                <h2 id="review-dialog-title" className="font-serif text-lg">{viewReview.product_name}</h2>
                <p className="mt-1 text-sm text-neutral-500">
                  Customer: {viewReview.user_name || "Guest"}
                </p>
              </div>
              <button
                type="button"
                aria-label="Close"
                onClick={closeView}
                className="rounded-md p-1 text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900"
              >
                <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
                  <path d="M6 6L18 18M18 6L6 18" strokeLinecap="round" />
                </svg>
              </button>
            </div>
            <dl className="mt-4 space-y-3 text-sm">
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Rating</dt>
                <dd className="flex items-center gap-1">
                  {Array.from({ length: 5 }).map((_, i) => (
                    <span key={i} className={i < viewReview.rating ? "text-amber-500" : "text-neutral-300"}>
                      ★
                    </span>
                  ))}
                  <span className="ml-1">{viewReview.rating}/5</span>
                </dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Status</dt>
                <dd>
                  <span className={`rounded px-2 py-1 text-xs font-medium ${viewReview.is_approved === 1 ? "bg-green-100 text-green-700" : "bg-amber-100 text-amber-700"}`}>
                    {viewReview.is_approved === 1 ? "Approved" : "Pending"}
                  </span>
                </dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Date</dt>
                <dd>{new Date(viewReview.created_at).toLocaleString()}</dd>
              </div>
            </dl>
            {viewReview.comment && (
              <div className="mt-4 rounded-lg border border-neutral-200 p-4">
                <h3 className="text-xs font-medium uppercase tracking-wide text-neutral-500">Comment</h3>
                <p className="mt-2 whitespace-pre-line text-sm text-neutral-700">{viewReview.comment}</p>
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
