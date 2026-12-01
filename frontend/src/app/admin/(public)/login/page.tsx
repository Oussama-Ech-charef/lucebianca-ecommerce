"use client";

import Image from "next/image";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState, type FormEvent } from "react";

import PasswordInput from "@/components/password-input";

import {

  getAdminSession,
  loginAdmin,
  saveAdminSession,
} from "@/lib/admin";

/**
 * /admin/login — the one public admin page (spec section 7).
 *
 * Minimal, functional, deliberately separate from the storefront brand shell
 * (the spec describes no admin visual identity). On success the admin JWT is
 * stored under its own admin-only localStorage key + gate cookie and the
 * session is redirected to /admin/orders. API errors (401 invalid
 * credentials, 422 validation) surface verbatim.
 */
export default function AdminLoginPage() {
  const router = useRouter();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  // Already logged in? Don't show the login form — go straight to dashboard.
  useEffect(() => {
    if (getAdminSession() !== null) {
      router.replace("/admin/dashboard");
    }
  }, [router]);

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);

    if (email.trim() === "" || password === "") {
      setError("Email and password are required.");
      return;
    }

    setSubmitting(true);
    try {
      const payload = await loginAdmin(email.trim(), password);
      saveAdminSession(payload);
      router.replace("/admin/dashboard");
    } catch (err) {
      setError(err instanceof Error ? err.message : "Login failed. Try again.");
      setSubmitting(false);
    }
  }

  return (
    <main className="flex min-h-screen flex-col items-center justify-center bg-neutral-50 px-4 py-12">
      <div className="w-full max-w-md">
        <div className="mb-8 flex flex-col items-center text-center">
          <Link href="/" className="inline-flex flex-col items-center gap-3">
            <Image
              src="/logo.png"
              alt="Luce Bianca"
              width={126}
              height={84}
              priority
              className="h-14 w-auto"
            />
            <div>
              <p className="font-serif text-2xl font-medium tracking-tight text-neutral-900">
                Luce Bianca
              </p>
              <p className="mt-0.5 text-[11px] uppercase tracking-[0.3em] text-neutral-500">
                Admin Panel
              </p>
            </div>
          </Link>
        </div>

        <form
          onSubmit={handleSubmit}
          className="rounded-2xl border border-neutral-200 bg-white p-7 shadow-sm sm:p-8"
        >
          <div className="mb-6">
            <h1 className="font-serif text-xl font-medium text-neutral-900">
              Sign in
            </h1>
            <p className="mt-1 text-xs text-neutral-500">
              Access orders, catalog, customers, and store settings.
            </p>
          </div>

          <div className="space-y-4">
            <div>
              <label
                htmlFor="admin-email"
                className="block text-sm font-medium text-neutral-700"
              >
                Email
              </label>
              <input
                id="admin-email"
                type="email"
                autoComplete="email"
                placeholder="admin@lucebianca.com"
                value={email}
                onChange={(event) => setEmail(event.target.value)}
                className="mt-1.5 w-full rounded-lg border border-neutral-200 bg-white px-3.5 py-2.5 text-sm text-neutral-900 placeholder:text-neutral-400 outline-none transition-colors focus:border-neutral-900 focus:ring-2 focus:ring-neutral-900/10"
              />
            </div>

            <div>
              <label
                htmlFor="admin-password"
                className="block text-sm font-medium text-neutral-700"
              >
                Password
              </label>
              <PasswordInput
                id="admin-password"
                autoComplete="current-password"
                placeholder="Enter your password"
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                className="mt-1.5 w-full rounded-lg border border-neutral-200 bg-white px-3.5 py-2.5 text-sm text-neutral-900 placeholder:text-neutral-400 outline-none transition-colors focus:border-neutral-900 focus:ring-2 focus:ring-neutral-900/10"
              />
            </div>
          </div>

          {error !== null && (
            <p
              role="alert"
              className="mt-4 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700"
            >
              {error}
            </p>
          )}

          <button
            type="submit"
            disabled={submitting}
            className="mt-6 w-full rounded-lg bg-neutral-900 px-4 py-2.5 text-sm font-medium text-white transition-colors hover:bg-neutral-700 disabled:cursor-not-allowed disabled:opacity-60"
          >
            {submitting ? "Signing in…" : "Sign in"}
          </button>
        </form>

        <nav
          aria-label="Admin login links"
          className="mt-6 flex flex-wrap items-center justify-center gap-x-5 gap-y-2 text-xs text-neutral-500"
        >
          <Link href="/" className="font-medium text-neutral-700 hover:text-neutral-900 hover:underline underline-offset-4">
            ← Back to Store
          </Link>
          <Link href="/shop" className="hover:text-neutral-900 hover:underline underline-offset-4">
            Shop
          </Link>
          <Link href="/login" className="hover:text-neutral-900 hover:underline underline-offset-4">
            Customer Sign In
          </Link>
          <Link href="/contact" className="hover:text-neutral-900 hover:underline underline-offset-4">
            Support
          </Link>
        </nav>
      </div>
    </main>
  );
}