"use client";

import { api, ApiError, type RequestOptions } from "./api";
import { clearCustomerSession, customerSessionEpoch, getLatestCustomerSession, saveCustomerSession } from "./customer-session";
import type { CustomerAuthPayload } from "./types";

let refreshing: Promise<CustomerAuthPayload> | null = null;

export async function withCustomerSessionLock<T>(operation: () => Promise<T>): Promise<T> {
  return typeof navigator !== "undefined" && navigator.locks
    ? navigator.locks.request("lucebianca:customer:refresh", operation)
    : operation();
}

async function refresh(failedToken: string, userId: number): Promise<CustomerAuthPayload> {
  if (refreshing) return refreshing;
  if (typeof navigator === "undefined" || !navigator.locks) {
    // Cookie rotation cannot be serialized across tabs without this primitive.
    // Keep existing credentials intact and require an explicit sign-in instead.
    throw new ApiError(401, "Please sign in again to renew your session in this browser.");
  }
  refreshing = withCustomerSessionLock(async () => {
    const current = getLatestCustomerSession();
    if (!current || current.user.id !== userId) throw new ApiError(401, "Your session has ended. Please sign in again.");
    if (current.token !== failedToken) return current;
    const generation = customerSessionEpoch();
    let payload: CustomerAuthPayload;
    try {
      payload = await api<CustomerAuthPayload>("/api/auth/refresh", {
        method: "POST", body: current.refresh_token ? { refresh_token: current.refresh_token } : {},
      });
    } catch (error) {
      const latest = getLatestCustomerSession();
      if (latest?.user.id === userId && latest.token !== failedToken) return latest;
      if (latest?.user.id !== userId || generation !== customerSessionEpoch()) {
        throw new ApiError(409, "Your account session changed. Please reload this page.", { code: "session_changed" });
      }
      if (error instanceof ApiError && [401, 422].includes(error.status)) {
        if (latest.token === failedToken) clearCustomerSession();
        throw new ApiError(401, "Your session has ended. Please sign in again.");
      }
      throw error;
    }
    const latest = getLatestCustomerSession();
    if (!latest || latest.user.id !== userId || generation !== customerSessionEpoch()
      || !payload || typeof payload.token !== "string" || payload.user?.id !== userId) {
      throw new ApiError(401, "Your session has ended. Please sign in again.");
    }
    saveCustomerSession(payload);
    return payload;
  }).finally(() => { refreshing = null; });
  return refreshing;
}

/** Retry only a definitive authentication rejection, once, with the same request body. */
export async function customerRequest<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const session = getLatestCustomerSession();
  if (!session) throw new ApiError(401, "Your session has ended. Please sign in again.");
  const generation = customerSessionEpoch();
  const assertSameIdentity = () => {
    if (getLatestCustomerSession()?.user.id !== session.user.id || generation !== customerSessionEpoch()) {
      throw new ApiError(409, "Your account session changed. Please reload this page.", { code: "session_changed" });
    }
  };
  try {
    const result = await api<T>(path, { ...options, token: session.token });
    assertSameIdentity();
    return result;
  } catch (error) {
    if (!(error instanceof ApiError) || error.status !== 401) throw error;
    assertSameIdentity();
    const renewed = await refresh(session.token, session.user.id);
    assertSameIdentity();
    if (renewed.user.id !== session.user.id) {
      throw new ApiError(409, "Your account session changed. Please reload this page.", { code: "session_changed" });
    }
    try {
      const result = await api<T>(path, { ...options, token: renewed.token });
      assertSameIdentity();
      return result;
    } catch (retryError) {
      assertSameIdentity();
      if (retryError instanceof ApiError && retryError.status === 401
        && getLatestCustomerSession()?.token === renewed.token) clearCustomerSession();
      throw retryError;
    }
  }
}
