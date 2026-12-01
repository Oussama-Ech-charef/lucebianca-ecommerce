import Hero from "@/components/hero";
import Link from "next/link";

import { fetchNewArrivals, fetchSpecialOffers } from "@/lib/storefront";
import type { ShopProduct } from "@/lib/types";
import ProductCard from "./shop/product-card";

export const dynamic = "force-dynamic";

export default async function Home() {
  // Both catalog sections are independent; one failure must not hide the other.
  const [arrivalsResult, offersResult] = await Promise.allSettled([
    fetchNewArrivals(8),
    fetchSpecialOffers(8),
  ]);
  const newArrivals = arrivalsResult.status === "fulfilled" ? arrivalsResult.value.data : [];
  const specialOffers = offersResult.status === "fulfilled" ? offersResult.value.data : [];

  return (
    <>
      <Hero />

      {newArrivals.length > 0 && (
        <section className="mx-auto w-full max-w-6xl px-4 py-16 sm:px-6 lg:px-8">
          <div className="mb-8 flex items-center justify-between">
            <h2 className="font-serif text-3xl tracking-tight">New Arrivals</h2>
            <Link
              href="/shop"
              className="text-sm font-medium text-neutral-900 underline underline-offset-4"
            >
              View all
            </Link>
          </div>
          <div className="grid grid-cols-2 gap-x-4 gap-y-8 sm:grid-cols-3 lg:grid-cols-4">
            {newArrivals.map((product: ShopProduct) => (
              <ProductCard key={product.id} product={product} />
            ))}
          </div>
        </section>
      )}

      {specialOffers.length > 0 && (
        <section className="mx-auto w-full max-w-6xl px-4 py-16 sm:px-6 lg:px-8">
          <div className="mb-8 flex items-center justify-between">
            <h2 className="font-serif text-3xl tracking-tight">Special Offers</h2>
            <Link
              href="/shop"
              className="text-sm font-medium text-neutral-900 underline underline-offset-4"
            >
              View all
            </Link>
          </div>
          <div className="grid grid-cols-2 gap-x-4 gap-y-8 sm:grid-cols-3 lg:grid-cols-4">
            {specialOffers.map((product: ShopProduct) => (
              <ProductCard key={product.id} product={product} />
            ))}
          </div>
        </section>
      )}
    </>
  );
}
