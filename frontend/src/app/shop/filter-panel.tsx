"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import CustomSelect from "@/components/custom-select";
import { FloatingInput } from "@/components/floating-field";
import type { Category } from "@/lib/types";

export type CurrentFilters = {
  search?: string;
  category?: string;
  size?: string;
  color?: string;
  min_price?: string;
  max_price?: string;
};

/**
 * Server-driven filters: every change navigates to a real /shop URL with
 * query params, so each filter result is a crawlable page (spec: SEO).
 */
export default function FilterPanel({
  categories,
  current,
}: {
  categories: Category[];
  current: CurrentFilters;
}) {
  const router = useRouter();
  const [search, setSearch] = useState(current.search ?? "");
  const [category, setCategory] = useState(current.category ?? "");
  const [size, setSize] = useState(current.size ?? "");
  const [color, setColor] = useState(current.color ?? "");
  const [minPrice, setMinPrice] = useState(current.min_price ?? "");
  const [maxPrice, setMaxPrice] = useState(current.max_price ?? "");

  function navigate(values: Record<string, string>) {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(values)) {
      if (value) {
        params.set(key, value);
      }
    }
    const query = params.toString();
    router.push(`/shop${query ? `?${query}` : ""}`, { scroll: false });
  }

  function apply() {
    navigate({ search, category, size, color, min_price: minPrice, max_price: maxPrice });
  }

  function clear() {
    setSearch("");
    setCategory("");
    setSize("");
    setColor("");
    setMinPrice("");
    setMaxPrice("");
    navigate({});
  }

  return (
    <div className="flex flex-wrap items-end gap-3 rounded-xl border border-neutral-200 bg-white p-4">
      <FloatingInput
        id="shop-filter-search"
        label="Search"
        type="search"
        value={search}
        onChange={(event) => setSearch(event.target.value)}
        containerClassName="min-w-[14rem] flex-1"
      />

      <div className="block min-w-[11rem] text-xs font-medium uppercase tracking-wide text-neutral-500">
        <span className="mb-1 block">Category</span>
        <CustomSelect
          ariaLabel="Category"
          value={category}
          placeholder="All categories"
          compact
          options={[
            { value: "", label: "All categories" },
            ...categories.map((item) => ({
              value: item.slug,
              label: item.name,
            })),
          ]}
          onChange={(nextValue) => setCategory(nextValue)}
        />
      </div>

      <FloatingInput
        id="shop-filter-size"
        label="Size"
        type="text"
        value={size}
        onChange={(event) => setSize(event.target.value)}
        containerClassName="w-28"
      />

      <FloatingInput
        id="shop-filter-color"
        label="Color"
        type="text"
        value={color}
        onChange={(event) => setColor(event.target.value)}
        containerClassName="w-32"
      />

      <FloatingInput
        id="shop-filter-min-price"
        label="Min price"
        type="number"
        min="0"
        step="0.01"
        value={minPrice}
        onChange={(event) => setMinPrice(event.target.value)}
        containerClassName="w-28"
      />

      <FloatingInput
        id="shop-filter-max-price"
        label="Max price"
        type="number"
        min="0"
        step="0.01"
        value={maxPrice}
        onChange={(event) => setMaxPrice(event.target.value)}
        containerClassName="w-28"
      />

      <div className="flex gap-2">
        <button
          type="button"
          onClick={apply}
          className="rounded-md bg-neutral-900 px-4 py-2 text-sm text-white transition-colors hover:bg-neutral-700"
        >
          Apply filters
        </button>
        <button
          type="button"
          onClick={clear}
          className="rounded-md border border-neutral-300 px-4 py-2 text-sm text-neutral-700 transition-colors hover:bg-neutral-100"
        >
          Clear
        </button>
      </div>
    </div>
  );
}