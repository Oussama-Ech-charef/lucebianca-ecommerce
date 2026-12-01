"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import { ApiError } from "@/lib/api";
import { getCustomerSession } from "@/lib/customer-auth";
import { sequentialPoll } from "@/lib/sequential-poll";
import {
  fetchPaymentStatus,
  formatPrice,
  initiateCardPayment,
  redirectToCardPayment,
} from "@/lib/storefront";

type Phase = "loading" | "ready" | "redirecting" | "polling" | "paid" | "failed" | "review" | "error";

export default function PaymentView({ orderId }: { orderId: string }) {
  const searchParams = useSearchParams();
  const lookupToken = searchParams.get("token") ?? undefined;
  // The customer return hint never proves whether a payment succeeded.
  // Informational only: the AUTHORITATIVE state always comes from polling
  // GET /api/payments/status (which reflects the server-to-server callback).
  const payHint = searchParams.get("pay");
  const returnedFromGateway = payHint === "success" || payHint === "failure";
  const [phase, setPhase] = useState<Phase>("loading");
  const [message, setMessage] = useState<string | null>(null);
  const [total, setTotal] = useState<string | null>(null);
  const [attempts, setAttempts] = useState(0);
  const [canRetry, setCanRetry] = useState(false);
  const [pollExhausted, setPollExhausted] = useState(false);
  const pollStop = useRef<(() => void) | null>(null);

  const stopPolling = useCallback(() => {
    pollStop.current?.();
    pollStop.current = null;
  }, []);

  useEffect(() => stopPolling, [stopPolling]);

  const pollStatus = useCallback(async () => {
    setPhase("polling");
    setMessage("Waiting for payment confirmation — this updates automatically.");
    setAttempts(0);
    setPollExhausted(false);
    stopPolling();
    pollStop.current = sequentialPoll({
      request: (signal) => fetchPaymentStatus(orderId, lookupToken, getCustomerSession()?.token, signal),
      onAttempt: setAttempts,
      onResult: (res) => {
        setTotal(res.data.total_amount);
        setCanRetry(res.data.can_retry === true);
        if (res.data.reconciliation_required) {
          setPhase("review");
          setMessage("The store needs to review this payment. Please contact us before trying again.");
          return true;
        } else if (res.data.payment_status === "paid") {
          setPhase("paid");
          return true;
        } else if (res.data.payment_status === "failed") {
          setPhase("failed");
          setMessage(
            res.data.can_retry
              ? "The card payment did not complete. You can retry securely below."
              : "This payment cannot be retried. Please contact the store for help.",
          );
          return true;
        } else if (res.data.status === "cancelled") {
          setPhase("error");
          setMessage("This order was cancelled. Please contact the store if you need help.");
          return true;
        }
        return false;
      },
      onError: (e) => {
        if (e instanceof ApiError && e.status === 404) {
          setPhase("error");
          setMessage("Order not found. Check your confirmation link.");
          return true;
        }
        if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
          setPhase("error");
          setMessage("Your session has ended. Please sign in again to check this payment.");
          return true;
        }
        return false;
      },
      retryDelayMs: (e) => e instanceof ApiError && (e.status === 429 || e.status === 503)
        ? e.retryAfterMs : null,
      onExhausted: () => {
        setPollExhausted(true);
        setMessage("We could not confirm the payment yet. Check again or view your order later.");
      },
      maxAttempts: 40,
      delayMs: 3000,
    });
  }, [orderId, lookupToken, stopPolling]);

  // Initial status check: already-paid orders skip straight to confirmation.
  // When returning from Checkout (?pay=...), start polling automatically — the
  // server callback may still be in flight, so "pending" is expected, not an
  // error. Without the hint the page stays in "ready" for an explicit click.
  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    fetchPaymentStatus(orderId, lookupToken, getCustomerSession()?.token, controller.signal)
      .then((res) => {
        if (cancelled) return;
        setTotal(res.data.total_amount);
        setCanRetry(res.data.can_retry === true);
        if (res.data.reconciliation_required) {
          setPhase("review");
          setMessage("The store needs to review this payment. Please contact us before trying again.");
        } else if (res.data.payment_status === "paid") {
          setPhase("paid");
        } else if (res.data.payment_status === "failed") {
          setPhase("failed");
          setMessage(
            res.data.can_retry
              ? "The card payment did not complete. You can retry securely below."
              : "This payment cannot be retried. Please contact the store for help.",
          );
        } else if (res.data.status === "cancelled") {
          setPhase("error");
          setMessage("This order was cancelled. Please contact the store if you need help.");
        } else if (returnedFromGateway) {
          void pollStatus();
        } else {
          setPhase("ready");
          if (payHint === "cancelled") {
            setMessage("You left Checkout without completing payment. You can continue when ready.");
          }
        }
      })
      .catch((e) => {
        if (cancelled) return;
        setPhase("error");
        setMessage(
          e instanceof ApiError ? e.message : "Could not load this order.",
        );
      });
    return () => {
      cancelled = true;
      controller.abort();
      stopPolling();
    };
  }, [orderId, lookupToken, returnedFromGateway, payHint, pollStatus, stopPolling]);

  async function handlePayNow() {
    setPhase("redirecting");
    setMessage(null);
    try {
      const initiation = await initiateCardPayment(
        Number(orderId),
        lookupToken,
        getCustomerSession()?.token,
      );
      // Start polling in case the customer returns via back-navigation.
      void pollStatus();
      redirectToCardPayment(initiation.data, Number(orderId));
    } catch (e) {
      stopPolling();
      setPhase("error");
      setMessage(
        e instanceof ApiError ? e.message : "Could not start card payment.",
      );
    }
  }

  const confirmationHref =
    lookupToken != null
      ? `/order-confirmation?id=${encodeURIComponent(orderId)}&token=${encodeURIComponent(lookupToken)}`
      : `/account/orders/${encodeURIComponent(orderId)}`;

  return (
    <main className="mx-auto w-full max-w-2xl flex-1 px-6 py-12">
      <p className="text-xs uppercase tracking-[0.3em] text-neutral-500">
        Card payment
      </p>
      <h1 className="mt-2 font-serif text-3xl">Order #{orderId}</h1>
      {total != null ? (
        <p className="mt-2 text-sm text-neutral-600">
          Amount due:{" "}
          <span className="font-medium tabular-nums">{formatPrice(total)}</span>
        </p>
      ) : null}

      {phase === "loading" ? <p className="mt-6 text-sm">Loading…</p> : null}

      {phase === "ready" ? (
        <div className="mt-6 space-y-4">
          <p className="text-sm text-neutral-600">
            Continue to a secure hosted payment page to enter your card details.
          </p>
          <button
            type="button"
            onClick={handlePayNow}
            className="w-full rounded-lg bg-neutral-900 px-6 py-4 text-sm font-medium text-white hover:bg-neutral-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2"
          >
            Pay securely by card
          </button>
          <button
            type="button"
            onClick={() => void pollStatus()}
            className="w-full text-sm text-neutral-600 underline underline-offset-4 hover:text-neutral-900"
          >
            I already paid — check status
          </button>
        </div>
      ) : null}

      {phase === "redirecting" ? (
        <p role="status" className="mt-6 text-sm">
          Opening secure Checkout…
        </p>
      ) : null}

      {phase === "polling" ? (
        <div className="mt-6 space-y-4">
          <p role="status" className="text-sm text-neutral-600">
            {message} {attempts > 0 ? `(check ${attempts})` : null}
          </p>
          {pollExhausted ? (
            <button type="button" onClick={() => void pollStatus()} className="block text-sm text-neutral-900 underline underline-offset-4">
              Check payment status again
            </button>
          ) : null}
          <Link
            href={confirmationHref}
            className="inline-block rounded-lg border border-neutral-300 px-6 py-3 text-sm font-medium hover:border-neutral-900"
          >
            View order
          </Link>
        </div>
      ) : null}

      {phase === "paid" ? (
        <div className="mt-6 space-y-4">
          <p role="status" className="rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800">
            Payment confirmed. Thank you!
          </p>
          <Link
            href={confirmationHref}
            className="inline-block rounded-lg bg-neutral-900 px-6 py-3 text-sm font-medium text-white hover:bg-neutral-700"
          >
            View confirmation
          </Link>
        </div>
      ) : null}

      {phase === "failed" ? (
        <div className="mt-6 space-y-4">
          <p role="alert" className="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
            {message ?? "Payment failed."}
          </p>
          {canRetry ? (
            <button
              type="button"
              onClick={handlePayNow}
              className="w-full rounded-lg bg-neutral-900 px-6 py-4 text-sm font-medium text-white hover:bg-neutral-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2"
            >
              Retry card payment
            </button>
          ) : (
            <Link href="/contact" className="block text-center text-sm font-medium text-neutral-900 underline underline-offset-4">
              Contact the store
            </Link>
          )}
          <Link
            href={confirmationHref}
            className="block text-center text-sm text-neutral-600 underline underline-offset-4 hover:text-neutral-900"
          >
            View order
          </Link>
        </div>
      ) : null}

      {phase === "review" ? (
        <div className="mt-6 space-y-4">
          <p role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
            {message}
          </p>
          <Link href="/contact" className="inline-block text-sm font-medium text-neutral-900 underline underline-offset-4">
            Contact the store
          </Link>
        </div>
      ) : null}

      {phase === "error" ? (
        <p role="alert" className="mt-6 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
          {message ?? "Something went wrong."}
        </p>
      ) : null}

      {phase !== "loading" && phase !== "paid" && message && phase !== "failed" && phase !== "review" && phase !== "error" ? (
        <p className="mt-4 text-xs text-neutral-500">{message}</p>
      ) : null}
    </main>
  );
}
