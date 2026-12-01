"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useCallback, useEffect, useState } from "react";

import { adminRequest, clearAdminSession, getAdminSession } from "@/lib/admin";
import { formatPrice } from "@/lib/storefront";
import { useToast } from "@/components/toast";

type PendingOrder = {
  id: number;
  customer_name: string;
  total_amount: string | number;
  payment_method: string;
  created_at: string;
};

type UnreadMessage = {
  id: number;
  name: string;
  email: string;
  message: string;
  created_at: string;
};

type PendingReview = {
  id: number;
  product_name: string;
  user_name: string | null;
  rating: number;
  comment: string | null;
  created_at: string;
};

type NotificationItem =
  | {
      key: string;
      kind: "order";
      id: number;
      createdAt: string;
      data: PendingOrder;
    }
  | {
      key: string;
      kind: "message";
      id: number;
      createdAt: string;
      data: UnreadMessage;
    }
  | {
      key: string;
      kind: "review";
      id: number;
      createdAt: string;
      data: PendingReview;
    };

type FilterKind = "all" | "order" | "message" | "review";

function formatDateTime(value: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString("en-GB", {
    day: "numeric",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export default function NotificationsClient() {
  const toast = useToast();
  const router = useRouter();
  const [filter, setFilter] = useState<FilterKind>("all");
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busyKey, setBusyKey] = useState<string | null>(null);
  const [items, setItems] = useState<NotificationItem[]>([]);
  const [counts, setCounts] = useState({ orders: 0, messages: 0, reviews: 0 });
  const [reloadKey, setReloadKey] = useState(0);

  const sessionExpired = useCallback(() => {
    setError("Your session has expired. Please sign in again.");
    clearAdminSession();
    router.replace("/admin/login");
  }, [router]);

  useEffect(() => {
    const session = getAdminSession();
    if (session === null) return;
    let cancelled = false;

    Promise.allSettled([
      adminRequest("/api/admin/orders?status=pending&per_page=20", session),
      adminRequest("/api/admin/messages?status=unread&per_page=20", session),
      adminRequest("/api/admin/reviews?status=pending&per_page=20", session),
    ])
      .then(async ([ordersRes, messagesRes, reviewsRes]) => {
        if (cancelled) return;

        for (const res of [ordersRes, messagesRes, reviewsRes]) {
          if (res.status === "fulfilled" && res.value.status === 401) {
            sessionExpired();
            return;
          }
        }

        const nextItems: NotificationItem[] = [];
        let ordersCount = 0;
        let messagesCount = 0;
        let reviewsCount = 0;

        if (ordersRes.status === "fulfilled" && ordersRes.value.ok) {
          const json = (await ordersRes.value.json().catch(() => null)) as {
            data?: PendingOrder[];
            meta?: { total?: number };
          } | null;
          const rows = Array.isArray(json?.data) ? json.data : [];
          ordersCount = typeof json?.meta?.total === "number" ? json.meta.total : rows.length;
          for (const row of rows) {
            nextItems.push({
              key: `order-${row.id}`,
              kind: "order",
              id: row.id,
              createdAt: row.created_at,
              data: row,
            });
          }
        }

        if (messagesRes.status === "fulfilled" && messagesRes.value.ok) {
          const json = (await messagesRes.value.json().catch(() => null)) as {
            data?: UnreadMessage[];
            meta?: { total?: number };
          } | null;
          const rows = Array.isArray(json?.data) ? json.data : [];
          messagesCount = typeof json?.meta?.total === "number" ? json.meta.total : rows.length;
          for (const row of rows) {
            nextItems.push({
              key: `message-${row.id}`,
              kind: "message",
              id: row.id,
              createdAt: row.created_at,
              data: row,
            });
          }
        }

        if (reviewsRes.status === "fulfilled" && reviewsRes.value.ok) {
          const json = (await reviewsRes.value.json().catch(() => null)) as {
            data?: PendingReview[];
            meta?: { total?: number };
          } | null;
          const rows = Array.isArray(json?.data) ? json.data : [];
          reviewsCount = typeof json?.meta?.total === "number" ? json.meta.total : rows.length;
          for (const row of rows) {
            nextItems.push({
              key: `review-${row.id}`,
              kind: "review",
              id: row.id,
              createdAt: row.created_at,
              data: row,
            });
          }
        }

        nextItems.sort((a, b) => {
          const ta = Date.parse(a.createdAt);
          const tb = Date.parse(b.createdAt);
          if (Number.isNaN(ta) || Number.isNaN(tb)) return 0;
          return tb - ta;
        });

        setCounts({ orders: ordersCount, messages: messagesCount, reviews: reviewsCount });
        setItems(nextItems);
        setError(null);
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : "Failed to load notifications.");
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoading(false);
          setRefreshing(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [reloadKey, sessionExpired]);

  async function handleQuickAction(
    key: string,
    path: string,
  ) {
    const session = getAdminSession();
    if (session === null) {
      sessionExpired();
      return;
    }
    setBusyKey(key);
    try {
      const response = await adminRequest(path, session, { method: "PUT" });
      if (response.status === 401) {
        sessionExpired();
        return;
      }
      if (response.ok) {
        toast.success("Notification updated.");
        setReloadKey((k) => k + 1);
      } else {
        toast.error("Action failed. Please try again.");
      }
    } catch {
      toast.error("Action failed. Please try again.");
    } finally {
      setBusyKey(null);
    }
  }

  const totalActionable = counts.orders + counts.messages + counts.reviews;
  const filteredItems = filter === "all" ? items : items.filter((item) => item.kind === filter);

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <h1 className="font-serif text-2xl font-medium tracking-tight text-neutral-900 sm:text-3xl">
            Notifications
          </h1>
          <p className="mt-1 text-sm text-neutral-500">
            Actionable pending orders, unread customer messages, and reviews awaiting moderation.
          </p>
        </div>
        <button
          type="button"
          onClick={() => {
            setRefreshing(true);
            setReloadKey((k) => k + 1);
          }}
          disabled={refreshing || loading}
          className="inline-flex items-center gap-2 self-start rounded-lg border border-neutral-200 bg-white px-3.5 py-2 text-xs font-medium text-neutral-700 transition-colors hover:border-neutral-900 hover:text-neutral-900 disabled:opacity-50 sm:self-auto"
        >
          {refreshing ? "Refreshing..." : "Refresh"}
        </button>
      </div>

      {/* Summary KPI cards */}
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div className="rounded-xl border border-neutral-200 bg-white p-4 shadow-xs">
          <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">All Actionable</p>
          <p className="mt-2 font-serif text-2xl font-medium tabular-nums text-neutral-900">{totalActionable}</p>
          <p className="mt-1 text-xs text-neutral-500">Items needing attention</p>
        </div>
        <div className="rounded-xl border border-neutral-200 bg-white p-4 shadow-xs">
          <div className="flex items-center justify-between">
            <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">Pending Orders</p>
            <span className="h-2 w-2 rounded-full bg-amber-500" aria-hidden="true" />
          </div>
          <p className="mt-2 font-serif text-2xl font-medium tabular-nums text-neutral-900">{counts.orders}</p>
          <Link href="/admin/orders" className="mt-1 inline-block text-xs font-medium text-neutral-600 hover:text-neutral-900 hover:underline">
            Manage orders →
          </Link>
        </div>
        <div className="rounded-xl border border-neutral-200 bg-white p-4 shadow-xs">
          <div className="flex items-center justify-between">
            <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">Unread Messages</p>
            <span className="h-2 w-2 rounded-full bg-blue-500" aria-hidden="true" />
          </div>
          <p className="mt-2 font-serif text-2xl font-medium tabular-nums text-neutral-900">{counts.messages}</p>
          <Link href="/admin/messages" className="mt-1 inline-block text-xs font-medium text-neutral-600 hover:text-neutral-900 hover:underline">
            Open inbox →
          </Link>
        </div>
        <div className="rounded-xl border border-neutral-200 bg-white p-4 shadow-xs">
          <div className="flex items-center justify-between">
            <p className="text-xs font-medium uppercase tracking-wide text-neutral-500">Pending Reviews</p>
            <span className="h-2 w-2 rounded-full bg-violet-500" aria-hidden="true" />
          </div>
          <p className="mt-2 font-serif text-2xl font-medium tabular-nums text-neutral-900">{counts.reviews}</p>
          <Link href="/admin/reviews" className="mt-1 inline-block text-xs font-medium text-neutral-600 hover:text-neutral-900 hover:underline">
            Moderate reviews →
          </Link>
        </div>
      </div>

      {/* Filter pills */}
      <div className="flex flex-wrap gap-2" role="group" aria-label="Filter notifications">
        {(
          [
            { key: "all", label: `All (${items.length})` },
            { key: "order", label: `Orders (${counts.orders})` },
            { key: "message", label: `Messages (${counts.messages})` },
            { key: "review", label: `Reviews (${counts.reviews})` },
          ] as const
        ).map((tab) => (
          <button
            key={tab.key}
            type="button"
            onClick={() => setFilter(tab.key)}
            className={`rounded-full px-3.5 py-1.5 text-xs font-medium transition-colors ${
              filter === tab.key
                ? "bg-neutral-900 text-white"
                : "border border-neutral-200 bg-white text-neutral-600 hover:border-neutral-900 hover:text-neutral-900"
            }`}
          >
            {tab.label}
          </button>
        ))}
      </div>

      {error && (
        <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      {/* Feed */}
      {loading ? (
        <div className="rounded-xl border border-neutral-200 bg-white py-12 text-center text-sm text-neutral-500">
          Loading notifications...
        </div>
      ) : filteredItems.length === 0 ? (
        <div className="rounded-xl border border-neutral-200 bg-white py-14 text-center">
          <p className="font-serif text-lg text-neutral-900">You&apos;re all caught up</p>
          <p className="mt-1 text-sm text-neutral-500">
            No pending notifications in this category right now.
          </p>
        </div>
      ) : (
        <div className="divide-y divide-neutral-100 overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-xs">
          {filteredItems.map((item) => {
            if (item.kind === "order") {
              const order = item.data;
              return (
                <div key={item.key} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                  <div className="flex items-start gap-3">
                    <span className="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full bg-amber-500" aria-hidden="true" />
                    <div>
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="rounded border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700">
                          Order
                        </span>
                        <p className="text-sm font-semibold text-neutral-900">
                          New pending order #{order.id}
                        </p>
                      </div>
                      <p className="mt-1 text-xs text-neutral-600">
                        {order.customer_name} · {formatPrice(order.total_amount)} · {order.payment_method.toUpperCase()}
                      </p>
                      <p className="mt-0.5 text-[11px] text-neutral-400">{formatDateTime(order.created_at)}</p>
                    </div>
                  </div>
                  <Link
                    href="/admin/orders"
                    className="self-start rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-xs font-medium text-neutral-700 transition-colors hover:border-neutral-900 hover:text-neutral-900 sm:self-center"
                  >
                    Review order →
                  </Link>
                </div>
              );
            }

            if (item.kind === "message") {
              const msg = item.data;
              return (
                <div key={item.key} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                  <div className="flex items-start gap-3 min-w-0">
                    <span className="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full bg-blue-500" aria-hidden="true" />
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="rounded border border-blue-200 bg-blue-50 px-2 py-0.5 text-[11px] font-medium text-blue-700">
                          Message
                        </span>
                        <p className="text-sm font-semibold text-neutral-900">
                          {msg.name} <span className="font-normal text-neutral-500">({msg.email})</span>
                        </p>
                      </div>
                      <p className="mt-1 line-clamp-2 text-xs text-neutral-600">{msg.message}</p>
                      <p className="mt-0.5 text-[11px] text-neutral-400">{formatDateTime(msg.created_at)}</p>
                    </div>
                  </div>
                  <div className="flex shrink-0 items-center gap-2 self-start sm:self-center">
                    <button
                      type="button"
                      disabled={busyKey === item.key}
                      onClick={() => handleQuickAction(item.key, `/api/admin/messages/${msg.id}/mark-read`)}
                      className="rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-xs font-medium text-neutral-700 transition-colors hover:border-neutral-900 hover:text-neutral-900 disabled:opacity-50"
                    >
                      {busyKey === item.key ? "Saving..." : "Mark as Read"}
                    </button>
                    <Link
                      href="/admin/messages"
                      className="rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-neutral-700"
                    >
                      Open
                    </Link>
                  </div>
                </div>
              );
            }

            const review = item.data;
            return (
              <div key={item.key} className="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
                <div className="flex items-start gap-3 min-w-0">
                  <span className="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full bg-violet-500" aria-hidden="true" />
                  <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="rounded border border-violet-200 bg-violet-50 px-2 py-0.5 text-[11px] font-medium text-violet-700">
                        Review · {review.rating}★
                      </span>
                      <p className="text-sm font-semibold text-neutral-900">
                        {review.product_name}
                      </p>
                      <span className="text-xs text-neutral-500">by {review.user_name || "Guest"}</span>
                    </div>
                    {review.comment && (
                      <p className="mt-1 line-clamp-2 text-xs text-neutral-600">{review.comment}</p>
                    )}
                    <p className="mt-0.5 text-[11px] text-neutral-400">{formatDateTime(review.created_at)}</p>
                  </div>
                </div>
                <div className="flex shrink-0 items-center gap-2 self-start sm:self-center">
                  <button
                    type="button"
                    disabled={busyKey === item.key}
                    onClick={() => handleQuickAction(item.key, `/api/admin/reviews/${review.id}/approve`)}
                    className="rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-neutral-700 disabled:opacity-50"
                  >
                    Approve
                  </button>
                  <button
                    type="button"
                    disabled={busyKey === item.key}
                    onClick={() => handleQuickAction(item.key, `/api/admin/reviews/${review.id}/reject`)}
                    className="rounded-lg border border-neutral-200 bg-white px-3 py-1.5 text-xs font-medium text-neutral-700 transition-colors hover:border-red-600 hover:text-red-600 disabled:opacity-50"
                  >
                    Reject
                  </button>
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
