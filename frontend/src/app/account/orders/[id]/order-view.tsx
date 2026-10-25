"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useState } from "react";
import { ApiError } from "@/lib/api";
import { getCustomerSession, useCustomerSession } from "@/lib/customer-auth";
import { fetchOrder, formatPrice } from "@/lib/storefront";
import type { OrderDetail } from "@/lib/types";
import InvoiceDownloadButton from "@/components/invoice-download-button";

export default function AccountOrderView({ orderId }: { orderId: string }) {
  const router = useRouter();
  const session = useCustomerSession();
  const [loadedOrder, setOrder] = useState<OrderDetail | null>(null);
  const [error, setError] = useState<string | null>(null);
  const token = session?.token;
  const order = loadedOrder?.user_id === session?.user.id ? loadedOrder : null;

  useEffect(() => {
    if (!getCustomerSession()) router.replace("/login");
    if (!token) return;
    let cancelled = false;
    fetchOrder(orderId, undefined, token).then(response => {
      if (!cancelled) { setOrder(response.data); setError(null); }
    }).catch(reason => {
      if (cancelled) return;
      if (reason instanceof ApiError && reason.status === 401) router.replace("/login");
      else setError(reason instanceof ApiError && reason.status === 404
        ? "Order not found." : "Could not load this order. Please return to your account and try again.");
    });
    return () => { cancelled = true; };
  }, [orderId, token, router]);

  return (
    <main className="mx-auto w-full max-w-3xl flex-1 px-6 py-12">
      <Link href="/account" className="text-sm text-neutral-600 underline underline-offset-4">Back to my account</Link>
      <h1 className="mt-6 font-serif text-3xl">Order #{orderId}</h1>
      {error ? <p role="alert" className="mt-6 text-sm text-red-700">{error}</p>
        : !order ? <p role="status" className="mt-6 text-sm text-neutral-600">Loading your order…</p>
        : <>
          <p className="mt-3 text-sm capitalize text-neutral-600">{order.status} · Payment {order.payment_status}</p>
          <ul className="mt-8 divide-y divide-neutral-200 border-y border-neutral-200">
            {order.items.map(item => (
              <li key={item.id} className="flex justify-between gap-4 py-4 text-sm">
                <div><Link href={`/product/${item.product_slug}`} className="font-serif text-base hover:underline">{item.product_name}</Link>
                  <p className="mt-1 text-neutral-600">{item.size} · {item.color} × {item.quantity}</p></div>
                <span className="tabular-nums">{formatPrice(Number(item.price_at_purchase) * item.quantity)}</span>
              </li>
            ))}
          </ul>
          <dl className="mt-6 space-y-2 text-sm">
            <div className="flex justify-between"><dt>Subtotal</dt><dd>{formatPrice(order.subtotal_amount)}</dd></div>
            {Number(order.discount_amount) > 0 ? <div className="flex justify-between"><dt>Discount</dt><dd>−{formatPrice(order.discount_amount)}</dd></div> : null}
            <div className="flex justify-between"><dt>Shipping</dt><dd>{formatPrice(order.shipping_cost)}</dd></div>
            <div className="flex justify-between border-t border-neutral-200 pt-3 font-medium"><dt>Total</dt><dd>{formatPrice(order.total_amount)}</dd></div>
          </dl>
          <section className="mt-8 rounded-lg border border-neutral-200 p-6">
            <h2 className="font-serif text-xl">Delivery details</h2>
            <p className="mt-3 text-sm">{order.customer_name} · {order.phone}</p>
            <p className="mt-2 whitespace-pre-line text-sm text-neutral-600">{order.shipping_address}{"\n"}{order.city} {order.postal_code}</p>
          </section>
          <InvoiceDownloadButton orderId={order.id} />
          {order.payment_method === "card" && order.status === "pending" && order.payment_status !== "paid" ? (
            <Link href={`/payment/${order.id}`} className="mt-6 inline-block rounded-lg bg-neutral-900 px-6 py-3 text-sm font-medium text-white">View card payment</Link>
          ) : null}
        </>}
    </main>
  );
}
