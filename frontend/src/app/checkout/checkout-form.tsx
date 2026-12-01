"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import { ApiError } from "@/lib/api";
import { useCart, type CartSnapshot } from "@/lib/cart-context";
import { fetchCustomerAccount, getCustomerSession } from "@/lib/customer-auth";
import {
  fetchPaymentConfig,
  fetchPublicSettings,
  formatPrice,
  initiateCardPayment,
  placeOrder,
  redirectToCardPayment,
  validateCart,
  type PaymentConfig,
  type PublicSettings,
} from "@/lib/storefront";
import type { CheckoutQuote, OrderDetail, OrderPlacementPayload } from "@/lib/types";
import type { CustomerUser } from "@/lib/types";
import { buildWhatsAppLink, normalizeWhatsAppNumber } from "@/lib/whatsapp";
import { readCityRates } from "@/lib/shipping-cities";

type PaymentMethod = "cod" | "whatsapp" | "card";

const inputClass =
  "mt-1 block w-full rounded-lg border border-neutral-300 px-3 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-neutral-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-1";
const errorClass =
  "mt-1 block w-full rounded-lg border border-red-400 px-3 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-red-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-1 focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-1";

const FIELD_LABELS: Record<string, string> = {
  name: "Full name",
  phone: "Phone",
  email: "Email",
  address: "Shipping address",
  city: "City",
  postalCode: "Postal code",
};

const FIELD_IDS: Record<string, string> = {
  name: "checkout-name",
  phone: "checkout-phone",
  email: "checkout-email",
  address: "checkout-address",
  city: "checkout-city",
  postalCode: "checkout-postal",
};

const FIELD_ORDER = ["name", "phone", "email", "address", "city", "postalCode"] as const;

function paymentLabel(method: string): string {
  if (method === "cod") return "Cash on Delivery";
  if (method === "whatsapp") return "Order via WhatsApp";
  if (method === "card") return "Secure card payment";
  return method;
}

function buildWhatsAppMessage(order: OrderDetail): string {
  const lines = order.items
    .map(
      (item) =>
        `- ${item.product_name} (${item.size}, ${item.color}) × ${item.quantity} — ${formatPrice(Number(item.price_at_purchase) * item.quantity)}`,
    )
    .join("\n");
  const addressParts = [order.shipping_address, order.city, order.postal_code].filter(Boolean).join(", ");
  const subtotal = order.subtotal_amount ?? order.total_amount;
  const shipping = order.shipping_cost ?? "0.00";
  const discount = Number(order.discount_amount ?? 0);
  return [
    `Hello Luce Bianca! I'd like to confirm my order.`,
    ``,
    `Order #${order.id}`,
    lines,
    ``,
    `Subtotal: ${formatPrice(subtotal)}`,
    ...(discount > 0
      ? [`Discount${order.coupon_code ? ` (${order.coupon_code})` : ""}: -${formatPrice(discount)}`]
      : []),
    `Shipping: ${Number(shipping) > 0 ? formatPrice(shipping) : "Free"}`,
    `Total: ${formatPrice(order.total_amount)}`,
    ``,
    `Name: ${order.customer_name}`,
    `Phone: ${order.phone}`,
    `Address: ${addressParts}`,
    ``,
    `Payment: ${paymentLabel(order.payment_method)}`,
  ].join("\n");
}

const ATTEMPT_KEY = "lucebianca:checkout:attempt:v1";
type CheckoutAttempt = {
  key: string;
  customerId: number | null;
  fingerprint: string;
  payload: OrderPlacementPayload;
  snapshot: CartSnapshot;
  uncertain: boolean;
};

function cartKey(items: { variant_id: number; quantity: number }[]): string {
  return JSON.stringify(items.map(({ variant_id, quantity }) => ({ variant_id, quantity }))
    .sort((a, b) => a.variant_id - b.variant_id));
}

function isQuote(value: unknown): value is CheckoutQuote {
  if (!value || typeof value !== "object") return false;
  const quote = value as CheckoutQuote;
  return Array.isArray(quote.items) && quote.items.length > 0
    && quote.items.every((item) => item !== null && typeof item === "object"
      && Number.isSafeInteger(item.variant_id) && item.variant_id > 0
      && Number.isSafeInteger(item.quantity) && item.quantity > 0
      && typeof item.unit_price === "string" && /^\d+\.\d{2}$/.test(item.unit_price))
    && [quote.subtotal_amount, quote.discount_amount, quote.shipping_cost, quote.total_amount]
      .every((amount) => typeof amount === "string" && /^\d+\.\d{2}$/.test(amount))
    && (quote.coupon_code === null || typeof quote.coupon_code === "string");
}

function quoteKey(quote: CheckoutQuote): string {
  return JSON.stringify({
    items: [...quote.items].sort((a, b) => a.variant_id - b.variant_id)
      .map(({ variant_id, quantity, unit_price }) => ({ variant_id, quantity, unit_price })),
    subtotal_amount: quote.subtotal_amount, discount_amount: quote.discount_amount,
    shipping_cost: quote.shipping_cost, total_amount: quote.total_amount, coupon_code: quote.coupon_code,
  });
}

function readAttempt(): CheckoutAttempt | null {
  if (typeof window === "undefined") return null;
  try {
    const attempt = JSON.parse(window.sessionStorage.getItem(ATTEMPT_KEY) ?? "null") as CheckoutAttempt | null;
    if (!attempt || typeof attempt.key !== "string" || typeof attempt.fingerprint !== "string"
      || !attempt.payload || !isQuote(attempt.payload.expected_quote) || !Array.isArray(attempt.snapshot)
      || !Array.isArray(attempt.payload.items) || typeof attempt.uncertain !== "boolean") return null;
    return attempt;
  } catch {
    return null;
  }
}

function saveAttempt(attempt: CheckoutAttempt): void {
  try {
    window.sessionStorage.setItem(ATTEMPT_KEY, JSON.stringify(attempt));
  } catch {
    throw new Error("Your browser could not save this checkout. Enable session storage before placing an order.");
  }
}

export default function CheckoutForm() {
  const router = useRouter();
  const { items, hydrated, captureSnapshot, reconcileCart, completePurchase } = useCart();

  const [name, setName] = useState("");
  const [phone, setPhone] = useState("");
  const [email, setEmail] = useState("");
  const [address, setAddress] = useState("");
  const [city, setCity] = useState("");
  const [postalCode, setPostalCode] = useState("");
  const [paymentMethod, setPaymentMethod] = useState<PaymentMethod>("cod");
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [serverError, setServerError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [customer, setCustomer] = useState<CustomerUser | null>(null);
  const [loadingCustomer, setLoadingCustomer] = useState(true);
  const [authError, setAuthError] = useState<string | null>(null);
  const [publicSettings, setPublicSettings] = useState<PublicSettings | null>(null);
  const [paymentConfig, setPaymentConfig] = useState<PaymentConfig | null>(null);
  const [couponCode, setCouponCode] = useState("");
  const [appliedCoupon, setAppliedCoupon] = useState<string | null>(null);
  const [quoted, setQuoted] = useState<{ key: string; value: CheckoutQuote } | null>(null);
  const [quoteLoading, setQuoteLoading] = useState(false);
  const [quoteNotice, setQuoteNotice] = useState<string | null>(null);
  const [recovering, setRecovering] = useState(false);
  const [recoveryAttempt, setRecoveryAttempt] = useState<CheckoutAttempt | null>(null);
  const [couponBusy, setCouponBusy] = useState(false);
  const [couponError, setCouponError] = useState<string | null>(null);

  const redirectingRef = useRef(false);
  const submitGuard = useRef(false);
  const attemptRef = useRef<CheckoutAttempt | null>(null);
  const currentCartKey = cartKey(items);
  const quoteContextKey = JSON.stringify([currentCartKey, appliedCoupon ?? "", city]);
  const cityRates = readCityRates(publicSettings?.shipping_cities);
  const quote = recovering ? recoveryAttempt?.payload.expected_quote ?? null
    : quoted?.key === quoteContextKey ? quoted.value : null;
  const couponPreview = quote?.coupon_code ? { ...quote, code: quote.coupon_code } : null;
  const summaryItems = recovering ? recoveryAttempt?.snapshot ?? items : items;

  useEffect(() => {
    const previous = readAttempt();
    attemptRef.current = previous;
    if (previous?.uncertain) {
      Promise.resolve().then(() => {
        setRecovering(true);
        setRecoveryAttempt(previous);
        setName(previous.payload.customer_name);
        setPhone(previous.payload.phone);
        setEmail(previous.payload.email);
        setAddress(previous.payload.shipping_address);
        setCity(previous.payload.city);
        setPostalCode(previous.payload.postal_code);
        setPaymentMethod(previous.payload.payment_method);
        setServerError("A previous checkout may have succeeded. Select ‘Check previous order’ to safely check the same order before starting another.");
      });
    }
  }, []);

  // Load customer data if logged in
  useEffect(() => {
    const session = getCustomerSession();
    if (session) {
      fetchCustomerAccount(session.token)
        .then((response) => {
          setCustomer(response.data);
          if (!attemptRef.current?.uncertain) {
            setName(response.data.name ?? "");
            setEmail(response.data.email ?? "");
            setPhone(response.data.phone ?? "");
          }
        })
        .catch((error) => {
          setAuthError(error instanceof ApiError && error.status === 401
            ? "Your session has ended. Sign in again before placing your order."
            : "We could not verify your account. Reload this page before placing your order.");
        })
        .finally(() => {
          setLoadingCustomer(false);
        });
    } else {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setLoadingCustomer(false);
    }
  }, []);

  // Load public settings (payment toggles, WhatsApp number, shipping) — cached via storefront fetch
  useEffect(() => {
    fetchPublicSettings()
      .then((res) => setPublicSettings(res.data))
      .catch(() => {
        // keep defaults (all enabled, fallback WhatsApp)
      });
    fetchPaymentConfig()
      .then((res) => setPaymentConfig(res.data))
      .catch(() => {
        // card stays hidden when the gateway status cannot be confirmed
      });
  }, []);

  // Empty-cart guard: if nothing is in the cart, go back.
  useEffect(() => {
    if (hydrated && items.length === 0 && !readAttempt()?.uncertain && !redirectingRef.current) {
      redirectingRef.current = true;
      router.replace("/cart");
    }
  }, [hydrated, items.length, recovering, router]);

  // Quotes are tied to quantities and the applied coupon, not stored prices.
  // Price reconciliation therefore does not trigger a validation loop.
  useEffect(() => {
    if (!hydrated || currentCartKey === "[]" || !city || readAttempt()?.uncertain) return;
    let cancelled = false;
    const snapshot = captureSnapshot();
    // eslint-disable-next-line react-hooks/set-state-in-effect -- track the new asynchronous quote request
    setQuoteLoading(true);
    validateCart(
      snapshot.map((item) => ({
        variant_id: item.variant_id,
        quantity: item.quantity,
        unit_price: item.unit_price,
      })), appliedCoupon ?? undefined, city,
    )
      .then((response) => {
        if (cancelled) {
          return;
        }
        reconcileCart(response.data.lines);
        const unavailable = response.data.lines.filter((line) => !line.available);
        if (unavailable.length > 0) {
          setQuoted(null);
          setServerError(
            unavailable
              .map((line) => {
                const item = snapshot.find((entry) => entry.variant_id === line.variant_id);
                const label = item
                  ? `${item.product_name} (${item.size}, ${item.color})`
                  : `Item #${line.variant_id}`;
                const quantity = line.available_quantity ?? 0;
                return quantity > 0
                  ? `${label} — only ${quantity} left. Please adjust the quantity in your cart.`
                  : `${label} is no longer available. Please remove it from your cart.`;
              })
              .join(" "),
          );
        } else if (isQuote(response.data.quote)) {
          setQuoted({ key: quoteContextKey, value: response.data.quote });
          if (response.data.lines.some((line) => line.price_changed)) {
            setQuoteNotice("Prices have changed. Your cart and order total now show the current prices.");
          }
          setServerError(null);
        } else {
          setQuoted(null);
          setServerError("We could not confirm your order total. Please try again.");
        }
      })
      .catch((error) => {
        if (!cancelled) {
          setQuoted(null);
          setServerError(
            error instanceof ApiError
              ? error.message
              : "Could not validate your cart right now. Please try again.",
          );
        }
      })
      .finally(() => {
        if (!cancelled) setQuoteLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [hydrated, currentCartKey, quoteContextKey, appliedCoupon, city, recovering, captureSnapshot, reconcileCart]);

  // Payment toggles from settings (defaults to enabled for fresh installs).
  // Card is offered only when the admin toggle and configured gateway allow it.
  const isCodEnabled = publicSettings?.payment_cod_enabled !== "0";
  const whatsappNumber = normalizeWhatsAppNumber(publicSettings?.whatsapp_number);
  const isWhatsappEnabled = publicSettings?.payment_whatsapp_enabled !== "0"
    && whatsappNumber !== null;
  const isCardToggleOn = publicSettings?.payment_card_enabled !== "0";
  const isCardAvailable =
    isCardToggleOn && (paymentConfig?.card_available ?? false);
  const estimatedSubtotal = Number(quote?.subtotal_amount ?? 0);
  const estimatedShipping = Number(quote?.shipping_cost ?? 0);
  const estimatedDiscount = Number(quote?.discount_amount ?? 0);
  const estimatedTotal = Number(quote?.total_amount ?? 0);

  // If the currently selected method becomes disabled via settings, switch to an enabled one
  // (derived selection — disable the cascading-render rule here; the update is
  // conditional and idempotent, not a render loop).
  useEffect(() => {
    if (!publicSettings) return;
    const fallback: PaymentMethod | null =
      isCodEnabled ? "cod" : isWhatsappEnabled ? "whatsapp" : isCardAvailable ? "card" : null;
    if (paymentMethod === "cod" && !isCodEnabled && fallback) {
      // eslint-disable-next-line react-hooks/set-state-in-effect
      setPaymentMethod(fallback);
    } else if (paymentMethod === "whatsapp" && !isWhatsappEnabled && fallback) {
      setPaymentMethod(fallback);
    } else if (paymentMethod === "card" && !isCardAvailable && fallback) {
      setPaymentMethod(fallback);
    }
  }, [publicSettings, paymentConfig, isCodEnabled, isWhatsappEnabled, isCardAvailable, paymentMethod]);

  async function handleApplyCoupon() {
    if (submitting || recovering || couponBusy) return;
    const code = couponCode.trim();
    if (code === "") {
      setCouponError("Enter a coupon code.");
      return;
    }
    if (items.length === 0) {
      return;
    }
    if (!city) {
      setCouponError("Select your delivery city before applying a coupon.");
      return;
    }

    setCouponBusy(true);
    setCouponError(null);
    try {
      const response = await validateCart(
        captureSnapshot().map((item) => ({
          variant_id: item.variant_id,
          quantity: item.quantity,
        })), code, city,
      );
      if (!response.data.valid || !isQuote(response.data.quote)) {
        throw new Error("Review the availability of your cart before applying a coupon.");
      }
      reconcileCart(response.data.lines);
      const nextCoupon = response.data.quote.coupon_code;
      setAppliedCoupon(nextCoupon);
      setQuoted({ key: JSON.stringify([currentCartKey, nextCoupon ?? "", city]), value: response.data.quote });
      setCouponCode(nextCoupon ?? code);
    } catch (error) {
      setCouponError(
        error instanceof Error
          ? error.message
          : "Could not validate this coupon. Please try again.",
      );
    } finally {
      setCouponBusy(false);
    }
  }

  function handleRemoveCoupon() {
    if (submitting || recovering) return;
    setAppliedCoupon(null);
    setQuoted(null);
    setCouponCode("");
    setCouponError(null);
  }

  function discardRecoveryAttempt() {
    // This is an explicit customer choice. Never silently discard an
    // ambiguous attempt, because replaying its idempotency key is the only
    // safe way to discover whether stock was already reserved.
    try { window.sessionStorage.removeItem(ATTEMPT_KEY); } catch { /* State is still cleared in memory. */ }
    attemptRef.current = null;
    setRecovering(false);
    setRecoveryAttempt(null);
    setServerError(null);
    setQuoted(null);
  }

  function validate(): boolean {
    const next: Record<string, string> = {};
    if (name.trim().length < 2) {
      next.name = "Please enter your full name.";
    }
    if (!/^[0-9+()\-\s]{8,20}$/.test(phone.trim())) {
      next.phone = "Please enter a valid phone number.";
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) {
      next.email = "Please enter a valid email address.";
    }
    if (address.trim().length < 5) {
      next.address = "Please enter your shipping address.";
    }
    if (!city.trim()) {
      next.city = "Please enter your city.";
    }
    if (!postalCode.trim()) {
      next.postalCode = "Please enter your postal code.";
    }
    if (paymentMethod === "cod" && !isCodEnabled) {
      next.payment_method = "Cash on Delivery is currently disabled.";
    }
    if (paymentMethod === "whatsapp" && !isWhatsappEnabled) {
      next.payment_method = "Order via WhatsApp is currently disabled.";
    }
    if (paymentMethod === "card" && !isCardAvailable) {
      next.payment_method = "Card payment is currently unavailable. Please choose another method.";
    }
    setErrors(next);
    const hasErrors = Object.keys(next).length > 0;
    if (hasErrors) {
      const firstKey = FIELD_ORDER.find((key) => key in next);
      if (firstKey) {
        const id = FIELD_IDS[firstKey];
        // Defer until after React has flushed the error messages to the DOM.
        setTimeout(() => {
          const el = document.getElementById(id);
          if (el) {
            el.scrollIntoView({ behavior: "smooth", block: "center" });
            // Focus without causing an extra jump; the scroll above already
            // brought the field into view.
            try {
              (el as HTMLElement).focus({ preventScroll: true } as FocusOptions);
            } catch {
              (el as HTMLElement).focus();
            }
          }
        }, 50);
      }
    }
    return !hasErrors;
  }

  async function handleSubmit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (submitGuard.current || redirectingRef.current) return;
    submitGuard.current = true;
    setSubmitting(true);
    setServerError(null);
    let attempt = readAttempt() ?? attemptRef.current;
    let orderRequested = false;
    try {
      if (authError || loadingCustomer) return;
      const session = getCustomerSession();
      if (customer && !session) {
        setAuthError("Your session has ended. Sign in again before placing your order.");
        return;
      }
      const customerId = session?.user.id ?? null;
      if (attempt?.uncertain) {
        if (attempt.customerId !== customerId) {
          setServerError("Sign in to the account used for your previous checkout before checking that order.");
          return;
        }
        // Resolve the original request first. Its stock may already have been
        // reserved, so a new quote cannot decide whether it was successful.
        setRecovering(true);
        setRecoveryAttempt(attempt);
      } else {
        if (!validate() || couponBusy) return;
        const snapshot = captureSnapshot();
        if (snapshot.length === 0) {
          router.replace("/cart");
          return;
        }
        const check = await validateCart(
          snapshot.map(({ variant_id, quantity, unit_price }) => ({ variant_id, quantity, unit_price })),
          appliedCoupon ?? undefined, city,
        );
        reconcileCart(check.data.lines);
        if (!check.data.valid || !isQuote(check.data.quote)) {
          setQuoted(null);
          setServerError("Some items are no longer available in that quantity. Please review your cart.");
          return;
        }
        const freshQuote = check.data.quote;
        const snapshotKey = cartKey(snapshot);
        setQuoted({ key: JSON.stringify([snapshotKey, freshQuote.coupon_code ?? "", city]), value: freshQuote });
        if (!quote || quoteKey(quote) !== quoteKey(freshQuote)
          || snapshotKey !== currentCartKey || cartKey(captureSnapshot()) !== snapshotKey) {
          setAppliedCoupon(freshQuote.coupon_code);
          setQuoteNotice("Your order total or cart changed. Review the updated summary, then submit again to confirm.");
          return;
        }
        const payload: OrderPlacementPayload = {
          customer_name: name.trim(), phone: phone.trim(), email: email.trim(),
          shipping_address: address.trim(), city: city.trim(), postal_code: postalCode.trim(),
          payment_method: paymentMethod,
          items: snapshot.map(({ variant_id, quantity }) => ({ variant_id, quantity })).sort((a, b) => a.variant_id - b.variant_id),
          ...(freshQuote.coupon_code ? { coupon_code: freshQuote.coupon_code } : {}),
          expected_quote: freshQuote,
        };
        const fingerprint = JSON.stringify({ customerId, ...payload, expected_quote: quoteKey(freshQuote) });
        if (!attempt || attempt.fingerprint !== fingerprint) {
          attempt = { key: crypto.randomUUID(), customerId, fingerprint, payload, snapshot, uncertain: false };
        }
      }
      attempt = { ...attempt, uncertain: true };
      saveAttempt(attempt);
      attemptRef.current = attempt;
      orderRequested = true;
      const response = await placeOrder(attempt.payload, attempt.key, session?.token);
      const order = response?.data;
      if (!order || !Number.isSafeInteger(order.id) || order.id < 1 || !Array.isArray(order.items)) {
        throw new Error("The order response could not be confirmed.");
      }
      redirectingRef.current = true;
      await completePurchase(order.id, attempt.snapshot);
      try { window.sessionStorage.removeItem(ATTEMPT_KEY); } catch { /* A replay still resolves to this same order. */ }
      attemptRef.current = null;
      setRecovering(false);
      setRecoveryAttempt(null);

      // Card details are entered on hosted Checkout. Existing legacy attempts
      // retain their provider transport through the shared redirect helper.
      if (order.payment_method === "card") {
        try {
          const initiation = await initiateCardPayment(
            order.id,
            order.lookup_token,
            getCustomerSession()?.token,
            order.email ?? undefined,
          );
          redirectToCardPayment(initiation.data, order.id);
          return;
        } catch {
          // Order exists (stock reserved) but the gateway could not start —
          // send the customer to the payment page to retry instead of losing
          // the order. The token param preserves guest access.
          const tokenParam = order.lookup_token
            ? `?token=${encodeURIComponent(order.lookup_token)}`
            : "";
          router.push(`/payment/${order.id}${tokenParam}`);
          return;
        }
      }

      // WhatsApp flow: the order is already created (payment_status stays
      // pending) — the chat opens so the store can confirm details + arrange
      // delivery. Both tabs navigate; the confirmation page is the source of
      // truth for the order.
      let whatsappUnavailable = false;
      if (order.payment_method === "whatsapp") {
        const currentSettings = await fetchPublicSettings().catch(() => null);
        const recipient = normalizeWhatsAppNumber(currentSettings?.data.whatsapp_number);
        if (currentSettings && currentSettings.data.payment_whatsapp_enabled !== "0" && recipient) {
          window.open(buildWhatsAppLink(buildWhatsAppMessage(order), recipient), "_blank", "noopener,noreferrer");
        } else {
          // The order already exists. Recipient failure must never repeat its creation.
          whatsappUnavailable = true;
        }
      }

      const tokenParam = order.lookup_token ? `&token=${encodeURIComponent(order.lookup_token)}` : "";
      router.push(`/order-confirmation?id=${order.id}${tokenParam}${whatsappUnavailable ? "&whatsapp=unavailable" : ""}`);
    } catch (error) {
      redirectingRef.current = false;
      if (error instanceof ApiError && error.payload.code === "quote_changed" && isQuote(error.payload.quote)) {
        const freshQuote = error.payload.quote;
        setAppliedCoupon(freshQuote.coupon_code);
        setQuoted({ key: JSON.stringify([cartKey(freshQuote.items), freshQuote.coupon_code ?? "", city]), value: freshQuote });
        reconcileCart(freshQuote.items.map((line) => ({ ...line, requested_quantity: line.quantity, available: true })));
        setQuoteNotice("Your order total changed. Review the updated summary, then submit again to confirm.");
        setRecovering(false);
        setRecoveryAttempt(null);
        if (attempt) {
          attemptRef.current = { ...attempt, uncertain: false };
          try { saveAttempt(attemptRef.current); } catch { /* The saved uncertain request can still be replayed safely. */ }
        }
        return;
      }
      if (error instanceof ApiError && error.status === 401) {
        setAuthError("Your session has ended. Sign in again before placing your order.");
      }
      const ambiguous = orderRequested && (!(error instanceof ApiError)
        || error.status >= 500 || [401, 408, 429].includes(error.status) || error.payload.code === "session_changed");
      if (attempt && !ambiguous && orderRequested) {
        attemptRef.current = { ...attempt, uncertain: false };
        try { saveAttempt(attemptRef.current); } catch { /* Keep the already-persisted original request. */ }
      }
      setRecovering(ambiguous);
      setRecoveryAttempt(ambiguous ? attempt : null);
      setServerError(
        ambiguous
          ? "We could not confirm whether your order was placed. Select ‘Check previous order’ to safely check the same order."
          : error instanceof Error ? error.message : "Could not confirm your cart. Please try again.",
      );
    } finally {
      submitGuard.current = false;
      setSubmitting(false);
    }
  }

  return (
    <main className="mx-auto w-full max-w-6xl flex-1 px-6 py-10">
      <h1 className="font-serif text-3xl">Checkout</h1>

      {quoteNotice ? (
        <p role="status" className="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900">
          {quoteNotice}
        </p>
      ) : null}
      {authError ? (
        <p role="alert" className="mt-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700">
          {authError}{" "}<Link href="/login" className="underline underline-offset-4">Sign in</Link>
        </p>
      ) : null}

      <div className="mt-8 grid grid-cols-1 items-start gap-8 lg:grid-cols-[minmax(0,1fr)_320px]">
        <form onSubmit={handleSubmit} noValidate className="space-y-8">
          {customer && (
            <div className="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-700">
              <p className="font-medium text-green-700">Using your saved information</p>
              <p className="mt-1 text-xs text-neutral-600">
                You can edit any field before placing your order.
              </p>
            </div>
          )}
          <fieldset disabled={submitting || recovering} className="space-y-8">
          <div className="space-y-4">
            <div>
              <label htmlFor="checkout-name" className="text-sm text-neutral-700">
                Full name
              </label>
              <input
                id="checkout-name"
                type="text"
                autoComplete="name"
                value={name}
                onChange={(event) => setName(event.target.value)}
                placeholder="e.g. Yasmine Alaoui"
                className={errors.name ? errorClass : inputClass}
              />
              {errors.name && (
                <p className="mt-1 text-xs text-red-700">{errors.name}</p>
              )}
            </div>
            <div>
              <label htmlFor="checkout-phone" className="text-sm text-neutral-700">
                Phone
              </label>
              <input
                id="checkout-phone"
                type="tel"
                autoComplete="tel"
                value={phone}
                onChange={(event) => setPhone(event.target.value)}
                placeholder="e.g. 06 12 34 56 78"
                className={errors.phone ? errorClass : inputClass}
              />
              {errors.phone && (
                <p className="mt-1 text-xs text-red-700">{errors.phone}</p>
              )}
            </div>
            <div>
              <label htmlFor="checkout-email" className="text-sm text-neutral-700">
                Email
              </label>
              <input
                id="checkout-email"
                type="email"
                autoComplete="email"
                value={email}
                onChange={(event) => setEmail(event.target.value)}
                placeholder="e.g. yasmine@example.com"
                className={errors.email ? errorClass : inputClass}
              />
              {errors.email ? (
                <p className="mt-1 text-xs text-red-700">{errors.email}</p>
              ) : null}
            </div>
            <div>
              <label
                htmlFor="checkout-address"
                className="text-sm text-neutral-700"
              >
                Shipping address
              </label>
              <textarea
                id="checkout-address"
                autoComplete="street-address"
                value={address}
                onChange={(event) => setAddress(event.target.value)}
                placeholder="Street, number, city…"
                rows={3}
                className={errors.address ? errorClass : inputClass}
              />
              {errors.address && (
                <p className="mt-1 text-xs text-red-700">{errors.address}</p>
              )}
            </div>
            <div className="grid grid-cols-2 gap-4">
              <div>
                <label htmlFor="checkout-city" className="text-sm text-neutral-700">
                  City
                </label>
                <select
                  id="checkout-city"
                  autoComplete="address-level2"
                  value={city}
                  onChange={(event) => setCity(event.target.value)}
                  className={errors.city ? errorClass : inputClass}
                >
                  <option value="">Select a delivery city</option>
                  {recovering && city && !cityRates.some((rate) => rate.city === city) && <option value={city}>{city}</option>}
                  {cityRates.map((rate) => <option key={rate.city} value={rate.city}>{rate.city}</option>)}
                </select>
                {cityRates.length === 0 && !recovering && <p className="mt-1 text-xs text-neutral-600">Delivery rates are unavailable. Please contact the store.</p>}
                {errors.city && (
                  <p className="mt-1 text-xs text-red-700">{errors.city}</p>
                )}
              </div>
              <div>
                <label htmlFor="checkout-postal" className="text-sm text-neutral-700">
                  Postal code
                </label>
                <input
                  id="checkout-postal"
                  type="text"
                  autoComplete="postal-code"
                  value={postalCode}
                  onChange={(event) => setPostalCode(event.target.value)}
                  placeholder="e.g. 20000"
                  className={errors.postalCode ? errorClass : inputClass}
                />
                {errors.postalCode && (
                  <p className="mt-1 text-xs text-red-700">{errors.postalCode}</p>
                )}
              </div>
            </div>
          </div>

          <section>
            <h2 className="font-serif text-lg">Payment method</h2>
            <div className="mt-4 space-y-3">
              {isCodEnabled && (
                <label
                  className={`flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors ${
                    paymentMethod === "cod"
                      ? "border-neutral-900 bg-neutral-50"
                      : "border-neutral-200 hover:border-neutral-400"
                  }`}
                >
                  <input
                    type="radio"
                    name="payment"
                    value="cod"
                    checked={paymentMethod === "cod"}
                    onChange={() => setPaymentMethod("cod")}
                    className="mt-1 accent-neutral-900"
                  />
                  <span>
                    <span className="block text-sm font-medium text-neutral-900">
                      Cash on Delivery
                    </span>
                    <span className="mt-0.5 block text-xs text-neutral-500">
                      Pay in cash when your order arrives.
                    </span>
                  </span>
                </label>
              )}

              {isWhatsappEnabled && (
                <label
                  className={`flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors ${
                    paymentMethod === "whatsapp"
                      ? "border-neutral-900 bg-neutral-50"
                      : "border-neutral-200 hover:border-neutral-400"
                  }`}
                >
                  <input
                    type="radio"
                    name="payment"
                    value="whatsapp"
                    checked={paymentMethod === "whatsapp"}
                    onChange={() => setPaymentMethod("whatsapp")}
                    className="mt-1 accent-neutral-900"
                  />
                  <span>
                    <span className="block text-sm font-medium text-neutral-900">
                      Order via WhatsApp
                    </span>
                    <span className="mt-0.5 block text-xs text-neutral-500">
                      We send your order details on WhatsApp to confirm and
                      arrange delivery.
                    </span>
                  </span>
                </label>
              )}
              {!isCodEnabled && !isWhatsappEnabled && !isCardAvailable && (
                <p className="text-sm text-red-600">All payment methods are currently disabled. Please contact the store.</p>
              )}

              {isCardAvailable ? (
                <label
                  className={`flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors ${
                    paymentMethod === "card"
                      ? "border-neutral-900 bg-neutral-50"
                      : "border-neutral-200 hover:border-neutral-400"
                  }`}
                >
                  <input
                    type="radio"
                    name="payment"
                    value="card"
                    checked={paymentMethod === "card"}
                    onChange={() => setPaymentMethod("card")}
                    className="mt-1 accent-neutral-900"
                  />
                  <span>
                    <span className="block text-sm font-medium text-neutral-900">
                      Secure card payment
                    </span>
                    <span className="mt-0.5 block text-xs text-neutral-500">
                      Pay by card on Stripe&apos;s secure Checkout page.
                    </span>
                  </span>
                </label>
              ) : (
                <div
                  aria-disabled="true"
                  title={
                    !isCardToggleOn
                      ? "Card payment is disabled by the store"
                      : "Card payment is not configured yet"
                  }
                  className="flex cursor-not-allowed items-start gap-3 rounded-lg border border-neutral-200 bg-neutral-50 p-4 opacity-60"
                >
                  <input
                    type="radio"
                    disabled
                    aria-label="Card payment — currently unavailable"
                    className="mt-1"
                  />
                  <span>
                    <span className="block text-sm font-medium text-neutral-500">
                      Secure card payment
                    </span>
                    <span className="mt-0.5 block text-xs text-neutral-400">
                      {!isCardToggleOn
                        ? "Card payment is currently disabled."
                        : "Card payment is not configured yet — contact the store."}
                    </span>
                  </span>
                </div>
              )}
            </div>
          </section>
          </fieldset>

          {serverError ? (
            <div
              role="alert"
              className="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
            >
              {serverError}
              {recovering ? (
                <button
                  type="button"
                  onClick={discardRecoveryAttempt}
                  className="mt-3 block font-medium underline underline-offset-2"
                >
                  Start a new checkout instead
                </button>
              ) : null}
              {!recovering ? <Link
                href="/cart"
                className="mt-1 block text-amber-900 underline underline-offset-2"
              >
                Review your cart
              </Link> : null}
            </div>
          ) : null}

          {Object.keys(errors).length > 0 ? (
            <div
              id="checkout-validation-summary"
              role="alert"
              aria-live="assertive"
              className="rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-900"
            >
              <p className="font-medium">Please correct the highlighted fields before placing your order.</p>
              <ul className="mt-2 list-disc space-y-1 pl-5">
                {FIELD_ORDER.filter((key) => key in errors).map((key) => (
                  <li key={key}>
                    <a
                      href={`#${FIELD_IDS[key]}`}
                      onClick={(e) => {
                        e.preventDefault();
                        const el = document.getElementById(FIELD_IDS[key]);
                        if (el) {
                          el.scrollIntoView({ behavior: "smooth", block: "center" });
                          try {
                            (el as HTMLElement).focus({ preventScroll: true } as FocusOptions);
                          } catch {
                            (el as HTMLElement).focus();
                          }
                        }
                      }}
                      className="underline underline-offset-2 hover:text-red-700"
                    >
                      {FIELD_LABELS[key]}: {errors[key]}
                    </a>
                  </li>
                ))}
              </ul>
            </div>
          ) : null}

          <button
            type="submit"
            disabled={submitting || loadingCustomer || !!authError || (!recovering && (quoteLoading || couponBusy || !quote))}
            aria-busy={submitting}
            className="w-full rounded-lg bg-neutral-900 px-6 py-4 text-sm font-medium text-white transition-colors hover:bg-neutral-700 disabled:cursor-not-allowed disabled:bg-neutral-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-2"
          >
            {loadingCustomer
              ? "Loading your details…"
              : submitting
                ? recovering ? "Checking previous order…" : "Placing order…"
                : recovering ? "Check previous order"
                : !city ? "Select a delivery city"
                : !quote || quoteLoading ? "Checking order total…"
                : paymentMethod === "whatsapp"
                  ? "Send order via WhatsApp"
                  : paymentMethod === "card"
                    ? `Pay ${formatPrice(estimatedTotal)} by card`
                    : "Place order — pay on delivery"}
          </button>
          <p className="text-center text-xs text-neutral-400">
            By placing this order you agree to be contacted by the store to
            confirm delivery.
          </p>
        </form>

        <aside className="h-fit rounded-lg border border-neutral-200 p-6">
          <h2 className="font-serif text-xl">Order summary</h2>
          <ul className="mt-5 space-y-3">
            {summaryItems.map((item) => (
              <li
                key={item.variant_id}
                className="flex items-center justify-between gap-3 text-sm"
              >
                <span className="min-w-0 truncate text-neutral-700">
                  {item.product_name} · {item.size}, {item.color} × {item.quantity}
                </span>
                <span className="shrink-0 tabular-nums text-neutral-900">
                  {formatPrice(item.unit_price * item.quantity)}
                </span>
              </li>
            ))}
          </ul>

          <div className="mt-5 border-t border-neutral-200 pt-4">
            <label htmlFor="checkout-coupon" className="text-sm font-medium text-neutral-700">
              Coupon code
            </label>
            {couponPreview ? (
              <div className="mt-2 flex items-center justify-between gap-3 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">
                <span className="min-w-0">
                  <span className="font-medium">{couponPreview.code}</span>
                  <span className="block text-xs text-green-700">
                    {estimatedDiscount > 0
                      ? `${formatPrice(estimatedDiscount)} off your order`
                      : "Applied — no discount on this order"}
                  </span>
                </span>
                <button
                  type="button"
                  onClick={handleRemoveCoupon}
                  disabled={submitting || recovering}
                  className="shrink-0 text-xs font-medium underline underline-offset-2 hover:text-green-900"
                >
                  Remove
                </button>
              </div>
            ) : (
              <div className="mt-2 flex gap-2">
                <input
                  id="checkout-coupon"
                  type="text"
                  autoComplete="off"
                  spellCheck={false}
                  value={couponCode}
                  disabled={submitting || recovering || couponBusy}
                  onChange={(event) => {
                    setCouponCode(event.target.value);
                    setCouponError(null);
                  }}
                  onKeyDown={(event) => {
                    if (event.key === "Enter") {
                      event.preventDefault();
                      void handleApplyCoupon();
                    }
                  }}
                  placeholder="e.g. WELCOME10"
                  className="block w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm text-neutral-900 uppercase placeholder:normal-case placeholder:text-neutral-400 focus:border-neutral-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-900 focus-visible:ring-offset-1"
                />
                <button
                  type="button"
                  onClick={() => void handleApplyCoupon()}
                  disabled={couponBusy || submitting || recovering}
                  className="shrink-0 rounded-lg border border-neutral-900 px-4 py-2 text-sm font-medium text-neutral-900 transition-colors hover:bg-neutral-900 hover:text-white disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {couponBusy ? "Checking…" : "Apply"}
                </button>
              </div>
            )}
            {couponError ? (
              <p role="alert" className="mt-2 text-xs text-red-700">
                {couponError}
              </p>
            ) : null}
          </div>

          <dl className="mt-5 space-y-2 border-t border-neutral-200 pt-4 text-sm">
            <div className="flex items-center justify-between">
              <dt className="text-neutral-600">Subtotal</dt>
              <dd className="tabular-nums">{quote ? formatPrice(estimatedSubtotal) : "Checking…"}</dd>
            </div>
            {estimatedDiscount > 0 ? (
              <div className="flex items-center justify-between">
                <dt className="text-neutral-600">
                  Discount{couponPreview ? ` (${couponPreview.code})` : ""}
                </dt>
                <dd className="tabular-nums text-green-700">
                  −{formatPrice(estimatedDiscount)}
                </dd>
              </div>
            ) : null}
            <div className="flex items-center justify-between">
              <dt className="text-neutral-600">Shipping</dt>
              <dd className="tabular-nums">
                {quote ? estimatedShipping > 0 ? formatPrice(estimatedShipping) : "Free" : city ? "Checking…" : "Select a city"}
              </dd>
            </div>
            {publicSettings?.free_shipping_threshold &&
            Number(publicSettings.free_shipping_threshold) > 0 ? (
              <p className="text-xs text-neutral-500">
                Free shipping on orders over{" "}
                {formatPrice(Number(publicSettings.free_shipping_threshold))}.
              </p>
            ) : null}
            <div className="flex items-center justify-between border-t border-neutral-200 pt-3">
              <dt className="font-medium text-neutral-900">Total</dt>
              <dd className="font-serif text-lg tabular-nums">
                {quote ? formatPrice(estimatedTotal) : "Checking…"}
              </dd>
            </div>
          </dl>
          <p className="mt-2 text-xs text-neutral-400">
            Prices, discounts and shipping are confirmed by the store before you place your order.
          </p>
        </aside>
      </div>
    </main>
  );
}
