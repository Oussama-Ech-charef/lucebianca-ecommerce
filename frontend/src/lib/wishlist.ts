/**
 * Wishlist API layer — GET/POST/DELETE /api/wishlist (customer JWT required).
 *
 * POST and DELETE are guarded by CsrfMiddleware, so every mutation first
 * fetches a fresh token via GET /api/csrf-token and sends it back in the
 * `X-CSRF-Token` header (the header CsrfProtection reads from requests).
 */
import { ApiError, fetchCsrfToken } from "@/lib/api";
import { customerRequest as api } from "@/lib/customer-request";
import { customerSessionEpoch, getLatestCustomerSession } from "@/lib/customer-session";
import type { WishlistItem, WishlistMutation } from "@/lib/types";

/** GET /api/wishlist — the customer's saved products, newest first. */
export async function fetchWishlist(token: string) {
  const assertIdentity = bindIdentity(token);
  assertIdentity();
  return api<{ data: WishlistItem[] }>("/api/wishlist", { token });
}

function bindIdentity(token: string): () => void {
  const session = getLatestCustomerSession();
  const generation = customerSessionEpoch();
  if (!session || session.token !== token) {
    throw new ApiError(409, "Your account session changed. Please reload this page.", { code: "session_changed" });
  }
  return () => {
    if (getLatestCustomerSession()?.user.id !== session.user.id || customerSessionEpoch() !== generation) {
      throw new ApiError(409, "Your account session changed. Please reload this page.", { code: "session_changed" });
    }
  };
}

/** POST /api/wishlist — add a product (`added` false = already saved). */
export async function addToWishlist(
  productId: number,
  token: string,
): Promise<WishlistMutation> {
  const assertIdentity = bindIdentity(token);
  const csrfToken = await fetchCsrfToken();
  assertIdentity();
  const response = await api<{ data: WishlistMutation }>("/api/wishlist", {
    method: "POST",
    token,
    headers: { "X-CSRF-Token": csrfToken },
    body: { product_id: productId },
  });
  return response.data;
}

/** DELETE /api/wishlist/{productId} — remove a product (204 No Content). */
export async function removeFromWishlist(
  productId: number,
  token: string,
): Promise<void> {
  const assertIdentity = bindIdentity(token);
  const csrfToken = await fetchCsrfToken();
  assertIdentity();
  await api<void>(`/api/wishlist/${productId}`, {
    method: "DELETE",
    token,
    headers: { "X-CSRF-Token": csrfToken },
  });
}
