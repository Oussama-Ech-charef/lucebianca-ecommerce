"use client";

import { api } from "@/lib/api";
import { customerRequest, withCustomerSessionLock } from "./customer-request";
import { clearCustomerSession as clearSession } from "./customer-session";
import type {
  CustomerAuthPayload,
  CustomerOrder,
  CustomerUser,
  Paginated,
} from "@/lib/types";

/**
 * Customer auth + session layer (phase 13).
 *
 * Session security: the long-lived refresh token is now ALSO issued as an
 * HttpOnly/Secure/SameSite=Lax cookie (`lb_customer_refresh`, see
 * api/src/Controllers/AuthController.php). The cookie is not readable by JS,
 * but the API also returns the refresh token in JSON for older clients, so
 * it is exposed to scripts handling those responses. New sessions persist
 * ONLY the short-lived access JWT + profile
 * in localStorage; refresh/logout prefer the cookie (body token is a
 * backward-compat fallback for sessions created before the cookie flow).
 * Access calls use the short-lived JWT; account data is fetched fresh.
 */

export { getCustomerSession, saveCustomerSession, clearCustomerSession, useCustomerSession } from "./customer-session";

/** POST /api/auth/register — creates a customer account. */
export function registerCustomer(
  name: string,
  email: string,
  password: string,
  phone?: string,
) {
  return api<CustomerAuthPayload>("/api/auth/register", {
    method: "POST",
    body: { name, email, password, phone: phone || undefined },
  });
}

/** POST /api/auth/login — email/password login. */
export function loginCustomer(email: string, password: string) {
  return api<CustomerAuthPayload>("/api/auth/login", {
    method: "POST",
    body: { email, password },
  });
}

/**
 * POST /api/auth/google — registers or logs in via a Google Identity
 * Services id_token (verified server-side; account is created or linked by
 * verified email).
 */
export function googleLogin(idToken: string) {
  return api<CustomerAuthPayload>("/api/auth/google", {
    method: "POST",
    body: { id_token: idToken },
  });
}

/** POST /api/auth/logout — revokes the refresh token (idempotent, cookie-preferred). */
export function logoutCustomer(refreshToken?: string) {
  return withCustomerSessionLock(async () => {
    await api<void>("/api/auth/logout", {
      method: "POST",
      ...(refreshToken ? { body: { refresh_token: refreshToken } } : {}),
    });
    clearSession();
  });
}

/** Existing email ownership must be authenticated before Google can be linked. */
export async function linkCustomerGoogle(idToken: string) {
  return customerRequest<CustomerAuthPayload>("/api/auth/google", {
    method: "POST", body: { id_token: idToken },
  });
}

/** POST /api/auth/refresh — rotates via cookie when no legacy token is stored. */
export function refreshCustomerSession(refreshToken?: string) {
  return api<CustomerAuthPayload>("/api/auth/refresh", {
    method: "POST",
    ...(refreshToken ? { body: { refresh_token: refreshToken } } : { body: {} }),
  });
}

/** GET /api/account — the authenticated customer's profile. */
export function fetchCustomerAccount(token: string) {
  return customerRequest<{ data: CustomerUser }>("/api/account", { token });
}

/**
 * GET /api/auth/verify-email — confirms a customer's email via the one-time
 * token from the emailed link. Returns { message } on success.
 */
export function verifyCustomerEmail(token: string) {
  return api<{ message: string }>(
    `/api/auth/verify-email?token=${encodeURIComponent(token)}`,
  );
}

/**
 * POST /api/auth/resend-verification — re-sends the verification email. The
 * response is identical whether the email is unknown/verified/unverified.
 */
export function resendCustomerVerification(email: string) {
  return api<{ message: string }>("/api/auth/resend-verification", {
    method: "POST",
    body: { email },
  });
}

/**
 * POST /api/auth/forgot-password — requests a one-time reset link.
 * Anti-enumeration: identical message whether the email exists or not.
 */
export function requestPasswordReset(email: string) {
  return api<{ message: string }>("/api/auth/forgot-password", {
    method: "POST",
    body: { email },
  });
}

/**
 * POST /api/auth/reset-password — completes a reset with the emailed token.
 */
export function resetCustomerPassword(token: string, password: string) {
  return api<{ message: string }>("/api/auth/reset-password", {
    method: "POST",
    body: { token, password },
  });
}

/** GET /api/account/orders — the customer's own orders, paginated. */
export function fetchCustomerOrders(token: string, page = 1, perPage = 12) {
  return customerRequest<Paginated<CustomerOrder>>(
    `/api/account/orders?page=${page}&per_page=${perPage}`,
    { token },
  );
}
