import type { Metadata } from "next";
import Link from "next/link";
import { fetchPublicSettings, formatPrice } from "@/lib/storefront";
import { readCityRates, type CityRate } from "@/lib/shipping-cities";

export const metadata: Metadata = { title: "Shipping" };
export const dynamic = "force-dynamic";

// Match the existing checkout's non-negative, two-decimal settings contract.
function shippingAmount(value: unknown): number | null {
  if (typeof value !== "string" || !/^\d{1,8}(?:\.\d{1,2})?$/.test(value)) return null;
  return Number(value);
}

export default async function ShippingPage() {
  let rates: CityRate[] = [];
  let threshold: number | null = null;
  try {
    const { data } = await fetchPublicSettings();
    rates = readCityRates(data.shipping_cities);
    threshold = shippingAmount(data.free_shipping_threshold);
  } catch {
    // Never present invented prices when the settings service is unavailable.
  }

  return (
    <main className="mx-auto w-full max-w-3xl flex-1 px-6 py-14">
      <h1 className="font-serif text-3xl">Shipping</h1>
      <p className="mt-3 text-sm text-neutral-500">Delivery fees are confirmed in your checkout summary.</p>

      <section className="mt-8 rounded-lg border border-neutral-200 p-6" aria-labelledby="shipping-fees-heading">
        <h2 id="shipping-fees-heading" className="font-serif text-xl text-neutral-900">Shipping cost</h2>
        {rates.length === 0 ? (
          <p className="mt-3 text-sm text-neutral-700">Shipping rates are currently unavailable here. Check your order summary at checkout.</p>
        ) : (
          <ul className="mt-3 divide-y divide-neutral-100 text-sm text-neutral-700">
            {rates.map((rate) => <li key={rate.city} className="flex justify-between gap-4 py-2"><span>{rate.city}</span><span className="font-medium tabular-nums">{formatPrice(rate.cost)}</span></li>)}
          </ul>
        )}
        {threshold !== null && threshold > 0 ? (
          <p className="mt-3 text-sm text-neutral-700">
            Shipping is free when the merchandise subtotal reaches {formatPrice(threshold)} before discounts.
          </p>
        ) : threshold === 0 ? (
          <p className="mt-3 text-sm text-neutral-700">No free-shipping threshold is currently configured.</p>
        ) : null}
      </section>

      <section className="mt-8 text-sm leading-7 text-neutral-700">
        <h2 className="font-serif text-xl text-neutral-900">Delivery areas and timing</h2>
        <p className="mt-3">For delivery availability, timing, and tracking details, please <Link href="/contact" className="font-medium underline underline-offset-4">contact the store</Link>.</p>
      </section>
    </main>
  );
}
