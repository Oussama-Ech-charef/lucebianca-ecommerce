/**
 * API client — single place where the frontend talks to the PHP API.
 *
 * Base URL is centralized in `lib/config.ts` (`API_URL`); it falls back to
 * `http://localhost:8090` so `next dev` still works if the env is missing.
 * In production a missing `NEXT_PUBLIC_API_URL` is surfaced by
 * `warnIfPlaceholderConfig()` instead of inventing a URL.
 */
import { API_URL as CONFIGURED_API_URL } from "./config";

const API_BASE_URL = CONFIGURED_API_URL;

export type RequestOptions = {
  method?: "GET" | "POST" | "PUT" | "DELETE";
  body?: unknown;
  token?: string;
  headers?: Record<string, string>;
  /** Server-only fetch hint (Next RequestInit `next`), e.g. ISR revalidate. */
  next?: NextFetchRequestConfig;
  /** Next.js fetch cache mode (e.g. "no-store", "force-cache"). */
  cache?: RequestCache;
  signal?: AbortSignal;
  /** Deadline in milliseconds, including response-body parsing. Defaults to 30 s. */
  timeoutMs?: number;
};

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public payload: Record<string, unknown> = {},
    public retryAfterMs: number | null = null,
  ) {
    super(message);
    this.name = "ApiError";
  }
}

/** Retry-After permits delay seconds or an HTTP date. */
export function retryAfterMilliseconds(value: string | null, now = Date.now()): number | null {
  if (!value) return null;
  const trimmed = value.trim();
  if (/^\d+$/.test(trimmed)) {
    const seconds = Number(trimmed);
    return Number.isSafeInteger(seconds) ? Math.min(seconds * 1000, 2_147_483_647) : null;
  }
  if (!/[A-Za-z]/.test(trimmed)) return null;
  const date = Date.parse(trimmed);
  return Number.isFinite(date) ? Math.min(Math.max(0, date - now), 2_147_483_647) : null;
}

/** A timeout is an ambiguous transport outcome, not proof of server rollback. */
export class ApiTimeoutError extends Error {
  constructor() {
    super("The request timed out. Please try again.");
    this.name = "ApiTimeoutError";
  }
}

export async function api<T>(
  path: string,
  { method = "GET", body, token, headers, next, cache, signal, timeoutMs = 30_000 }: RequestOptions = {},
): Promise<T> {
  if (!Number.isFinite(timeoutMs) || timeoutMs <= 0 || timeoutMs > 2_147_483_647) {
    throw new RangeError("Request timeout must be a positive finite duration.");
  }
  const controller = new AbortController();
  let timedOut = false;
  const timer = setTimeout(() => { timedOut = true; controller.abort(); }, timeoutMs);
  const abortFromCaller = () => {
    clearTimeout(timer);
    controller.abort(signal?.reason);
  };
  if (signal?.aborted) abortFromCaller();
  else signal?.addEventListener("abort", abortFromCaller, { once: true });
  try {
    const response = await fetch(`${API_BASE_URL}${path}`, {
      method,
      // Refresh cookies travel on same-site API calls; access JWTs stay in headers.
      credentials: "include",
      headers: {
        "Content-Type": "application/json",
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...headers,
      },
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: controller.signal,
      ...(next ? { next } : {}),
      ...(cache ? { cache } : {}),
    });

    const data = (await response.json().catch((error: unknown) => {
      if (controller.signal.aborted) throw error;
      return null;
    })) as T | null;

    if (!response.ok) {
      const message =
        data && typeof data === "object" && "error" in data
          ? String((data as { error: unknown }).error)
          : `Request failed (${response.status})`;
      throw new ApiError(response.status, message,
        data && typeof data === "object" && !Array.isArray(data)
          ? data as Record<string, unknown>
          : {},
        retryAfterMilliseconds(response.headers?.get("Retry-After") ?? null),
      );
    }

    return data as T;
  } catch (error) {
    if (timedOut) throw new ApiTimeoutError();
    throw error;
  } finally {
    clearTimeout(timer);
    signal?.removeEventListener("abort", abortFromCaller);
  }
}

/**
 * GET /api/csrf-token — a fresh CSRF token for state-changing requests.
 * CsrfMiddleware (api/src/Core/CsrfMiddleware.php) validates it from the
 * `X-CSRF-Token` header on every POST/PUT/DELETE route it guards.
 */
export async function fetchCsrfToken(signal?: AbortSignal): Promise<string> {
  const data = await api<{ csrf_token: string }>("/api/csrf-token", { signal });
  return data.csrf_token;
}
