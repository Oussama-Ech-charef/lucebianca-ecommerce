/** A product-wide sale overrides variant prices only when it is positive and below base. */
export function effectiveSalePrice(basePrice: string, salePrice?: string | null): string | null {
  if (salePrice === null || salePrice === undefined || salePrice === "") return null;
  const sale = Number(salePrice);
  const base = Number(basePrice);
  return Number.isFinite(sale) && Number.isFinite(base) && sale > 0 && sale < base ? salePrice : null;
}

export function productPriceRange(
  basePrice: string,
  salePrice: string | null | undefined,
  variants: { price: string | null }[],
): { low: number; high: number } {
  const sale = effectiveSalePrice(basePrice, salePrice);
  if (sale !== null) return { low: Number(sale), high: Number(sale) };
  const prices = variants.map((variant) => Number(variant.price ?? basePrice)).filter(Number.isFinite);
  const fallback = Number(basePrice);
  return prices.length ? { low: Math.min(...prices), high: Math.max(...prices) } : { low: fallback, high: fallback };
}
