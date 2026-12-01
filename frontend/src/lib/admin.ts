/**
 * Admin data + session layer (phase 9).
 *
 * The admin panel is a deliberately separate session from the customer
 * storefront (spec section 4: admins are a fully separate table): tokens are
 * stored under their own localStorage key. A non-secret marker cookie
 * (`lb_admin_session`) lets `src/proxy.ts` gate /admin/* without
 * a flash of protected content. Neither key is reused by the customer cart
 * (`lucebianca:cart:v1`) or any future customer auth storage.
 *
 * Admin access expires without automatic renewal: the administrator signs in
 * again. Server-side session records still support logout and revocation.
 */

import { api, fetchCsrfToken } from "@/lib/api";
import { ADMIN_COOKIE_NAME, API_URL } from "./config";
import type {
  AdminAuthPayload,
  AdminOrder,
  OrderDetail,
  OrderStatus,
  Paginated,
  PaymentStatus,
} from "@/lib/types";

const SESSION_KEY = "lucebianca:admin:session:v1";
const SESSION_COOKIE = ADMIN_COOKIE_NAME;
const API_BASE = API_URL;

export type AdminOrderFilters = {
  page?: number;
  per_page?: number;
  status?: OrderStatus | "";
};

function readSession(): AdminAuthPayload | null {
  if (typeof window === "undefined") {
    return null;
  }
  try {
    const raw = window.localStorage.getItem(SESSION_KEY);
    if (!raw) {
      return null;
    }
    const parsed = JSON.parse(raw) as unknown;
    if (
      typeof parsed !== "object" ||
      parsed === null ||
      typeof (parsed as { token?: unknown }).token !== "string"
    ) {
      return null;
    }
    // Replace a gate cookie written by older versions, which contained a JWT.
    // The proxy only checks presence and never uses its value for authorization.
    const cookie = document.cookie.split(";").map((part) => part.trim())
      .find((part) => part.startsWith(`${SESSION_COOKIE}=`));
    if (cookie && cookie !== `${SESSION_COOKIE}=1`) setSessionCookie();
    return parsed as AdminAuthPayload;
  } catch {
    return null;
  }
}

function setSessionCookie(): void {
  const secure = typeof window !== "undefined" && window.location.protocol === "https:" ? "; Secure" : "";
  document.cookie = `${SESSION_COOKIE}=1; path=/; SameSite=Lax${secure}`;
}

function clearSessionCookie(): void {
  const secure = typeof window !== "undefined" && window.location.protocol === "https:" ? "; Secure" : "";
  document.cookie = `${SESSION_COOKIE}=; path=/; SameSite=Lax; Max-Age=0${secure}`;
}

/** POST /api/admin/auth/login — email/password admin login. */
export function loginAdmin(email: string, password: string) {
  return api<AdminAuthPayload>("/api/admin/auth/login", {
    method: "POST",
    body: { email, password },
  });
}

export async function logoutAdmin(token: string): Promise<void> {
  return api<void>("/api/admin/auth/logout", {
    method: "POST", body: {}, token,
    headers: { "X-CSRF-Token": await fetchCsrfToken() },
  });
}

/** Persists a fresh admin session (localStorage + gate cookie).
 * Only the short-lived access JWT + profile are stored; the refresh token
 * lives in its HttpOnly cookie (lb_admin_refresh) and is never written to
 * localStorage for new sessions.
 */
export function saveAdminSession(payload: AdminAuthPayload): void {
  window.localStorage.setItem(
    SESSION_KEY,
    JSON.stringify({ token: payload.token, admin: payload.admin }),
  );
  setSessionCookie();
}

/** Current admin session from localStorage, or null when absent/corrupt. */
export function getAdminSession(): AdminAuthPayload | null {
  return readSession();
}

/** Decode the expiry only for client navigation; the server verifies the JWT. */
export function adminTokenExpiry(token: string): number | null {
  try {
    const part = token.split(".")[1];
    if (!part) return null;
    const payload = JSON.parse(atob(part.replace(/-/g, "+").replace(/_/g, "/")));
    return typeof payload.exp === "number" && Number.isFinite(payload.exp) && payload.exp > 0
      ? payload.exp * 1000 : null;
  } catch {
    return null;
  }
}

/** Clears the admin session (localStorage + gate cookie) — logout. */
export function clearAdminSession(): void {
  try {
    window.localStorage.removeItem(SESSION_KEY);
  } catch {
    // Storage blocked — the cookie clear below still drops the gate.
  }
  clearSessionCookie();
}

/**
 * GET /api/admin/auth/me — verifies the admin JWT is still valid (real guard).
 * Requires the admin access token.
 */
export function fetchAdminMe(token: string) {
  return api<{ data: AdminAuthPayload["admin"] }>("/api/admin/auth/me", {
    token,
  });
}

/**
 * GET /api/admin/orders — paginated order list with optional status filter.
 * Requires the admin access token.
 */
export function fetchAdminOrders(filters: AdminOrderFilters, token: string) {
  const params = new URLSearchParams();
  params.set("page", String(filters.page ?? 1));
  params.set("per_page", String(filters.per_page ?? 12));
  if (filters.status) {
    params.set("status", filters.status);
  }
  return api<Paginated<AdminOrder>>(`/api/admin/orders?${params.toString()}`, {
    token,
  });
}

/**
 * GET /api/admin/orders/{id} — admin order detail with items.
 * Requires admin Bearer token; does not use guest lookup_token.
 */
export function fetchAdminOrderDetail(id: number, token: string) {
  return api<{ data: OrderDetail }>(`/api/admin/orders/${id}`, {
    token,
  });
}

/**
 * PUT /api/admin/orders/{id} — change an order's status / payment_status.
 * Returns the updated order with full items (same shape as GET /api/orders/{id}).
 */
export async function updateAdminOrder(
  id: number,
  fields: { status?: OrderStatus; payment_status?: PaymentStatus },
  token: string,
) {
  return api<{ data: OrderDetail }>(`/api/admin/orders/${id}`, {
    method: "PUT",
    body: fields,
    token,
    headers: { "X-CSRF-Token": await fetchCsrfToken() },
  });
}

/**
 * Raw authenticated admin request. Sends ONLY `session.token` as the Bearer
 * value (the session payload is a JSON object — sending it whole was the
 * cause of the admin 401s) and, on every mutating method, a fresh CSRF token
 * in the X-CSRF-Token header (CsrfMiddleware guards all admin
 * POST/PUT/DELETE routes). Returns the Response so callers keep their
 * existing ok/status/errors handling.
 */
export async function adminRequest(
  path: string,
  session: AdminAuthPayload,
  init: { method?: "GET" | "POST" | "PUT" | "DELETE"; body?: unknown; signal?: AbortSignal; beforeSend?: () => boolean } = {},
): Promise<Response> {
  const method = init.method ?? "GET";
  const headers: Record<string, string> = {
    Authorization: `Bearer ${session.token}`,
  };
  if (init.body !== undefined) {
    headers["Content-Type"] = "application/json";
  }
  if (method !== "GET") {
    headers["X-CSRF-Token"] = await fetchCsrfToken(init.signal);
  }

  if (init.signal?.aborted || (init.beforeSend && !init.beforeSend())) {
    throw new Error("The request was cancelled before it was sent.");
  }

  return fetch(`${API_BASE}${path}`, {
    method,
    credentials: "include",
    headers,
    signal: init.signal,
    body: init.body === undefined ? undefined : JSON.stringify(init.body),
  });
}

/**
 * Shared handler for a rejected admin JWT (expired/revoked): clears the
 * local session + gate cookie. Callers redirect to /admin/login and may
 * surface a session-expired message.
 */
export function handleExpiredAdminSession(): void {
  clearAdminSession();
}
