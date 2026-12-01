"use client";

import {
  createContext,
  useCallback,
  useContext,
  useMemo,
  useSyncExternalStore,
  type ReactNode,
} from "react";

import type { CartValidationLine } from "@/lib/types";

/**
 * Client-side cart state (phase 7).
 *
 * The cart lives entirely in React Context + localStorage — there is no
 * server session (the spec exposes only POST /api/cart validation and
 * POST /api/orders; a server cart would be redundant until checkout).
 *
 * The store is exposed via useSyncExternalStore: localStorage is read lazily
 * on the first client snapshot, so there is no hydration mismatch and no
 * "loaded" flash — the badge and panels reflect the real cart immediately
 * after hydration.
 *
 * Each item captures the variant's stock_quantity at add-time so the
 * quantity steppers are capped correctly; the API re-validates live stock
 * before an order is placed (see OrderService).
 */

export type CartItem = {
  /** Distinguishes a newly added line from a removed earlier purchase intent. */
  line_id?: string;
  variant_id: number;
  product_id: number;
  product_slug: string;
  product_name: string;
  image_url: string | null;
  size: string;
  color: string;
  sku: string;
  /** Unit price at add-time (variant.price ?? product.base_price). */
  unit_price: number;
  /** Stock captured at add-time — caps the quantity stepper. */
  stock_quantity: number;
  quantity: number;
};

export type CartInput = Omit<CartItem, "quantity" | "line_id">;

export type CartSnapshot = CartItem[];

type StoredCart = { items: CartItem[]; completed_order_ids: number[] };

type CartContextValue = {
  items: CartItem[];
  totalItems: number;
  totalPrice: number;
  hydrated: boolean;
  addItem: (item: CartInput, quantity?: number) => Promise<void>;
  removeItem: (variantId: number) => Promise<void>;
  /** Clamped to 1..stock_quantity. */
  updateQuantity: (variantId: number, quantity: number) => Promise<void>;
  clear: () => Promise<void>;
  captureSnapshot: () => CartSnapshot;
  reconcileCart: (lines: CartValidationLine[]) => Promise<void>;
  completePurchase: (orderId: number, snapshot: CartSnapshot) => Promise<void>;
};

const STORAGE_KEY = "lucebianca:cart:v1";
const MUTATION_LOCK = "lucebianca:cart:mutation";

const CartContext = createContext<CartContextValue | null>(null);

function isCartItem(value: unknown): value is CartItem {
  if (typeof value !== "object" || value === null) {
    return false;
  }
  const item = value as Record<string, unknown>;
  return (
    typeof item.variant_id === "number" &&
    typeof item.product_id === "number" &&
    typeof item.product_slug === "string" &&
    typeof item.product_name === "string" &&
    typeof item.quantity === "number" &&
    typeof item.unit_price === "number" &&
    typeof item.stock_quantity === "number"
  );
}

function readStorage(): StoredCart | null {
  if (typeof window === "undefined") {
    return null;
  }
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) {
      return { items: [], completed_order_ids: [] };
    }
    const parsed = JSON.parse(raw) as unknown;
    const stored = parsed && typeof parsed === "object" ? parsed as Partial<StoredCart> : null;
    const entries = Array.isArray(parsed) ? parsed : stored?.items;
    return {
      items: Array.isArray(entries) ? entries.filter(isCartItem).map((item) => ({
        ...item,
        line_id: item.line_id ?? `legacy:${item.variant_id}`,
      })) : [],
      completed_order_ids: Array.isArray(stored?.completed_order_ids)
        ? stored.completed_order_ids.filter((id) => Number.isSafeInteger(id) && id > 0)
        : [],
    };
  } catch {
    // Corrupt storage — start with an empty cart.
    return null;
  }
}

const EMPTY_ITEMS: CartItem[] = [];

// Module-level cache so getSnapshot() is referentially stable between writes
// (useSyncExternalStore re-renders on reference change). Hydrated once from
// localStorage on the first client snapshot; survives client-side navigation.
let cachedItems: CartItem[] | null = null;
let completedOrderIds = new Set<number>();
let localMutation = Promise.resolve();

/** Serialize every cart read/modify/write, across tabs when Web Locks exist. */
function withCartMutation<T>(operation: () => T | Promise<T>): Promise<Awaited<T>> {
  const run = () => Promise.resolve(operation());
  if (typeof navigator !== "undefined" && navigator.locks) {
    return navigator.locks.request(MUTATION_LOCK, run) as Promise<Awaited<T>>;
  }
  // Web Locks are unavailable in some older browsers. Queue same-tab writes;
  // cross-tab atomicity is only guaranteed where the platform lock exists.
  const queued = localMutation.then(run, run);
  localMutation = queued.then(() => undefined, () => undefined);
  return queued as Promise<Awaited<T>>;
}

function latestSnapshot(): CartItem[] {
  const stored = readStorage();
  if (stored !== null) {
    cachedItems = stored.items;
    completedOrderIds = new Set(stored.completed_order_ids);
  }
  return cachedItems ?? EMPTY_ITEMS;
}

function getSnapshot(): CartItem[] {
  if (cachedItems === null) {
    latestSnapshot();
    cachedItems ??= EMPTY_ITEMS;
  }
  return cachedItems;
}

function getServerSnapshot(): CartItem[] {
  return EMPTY_ITEMS;
}

const listeners = new Set<() => void>();

function onCartStorage(event: StorageEvent): void {
  if (event.key !== STORAGE_KEY && event.key !== null) return;
  try {
    if (event.storageArea !== null && event.storageArea !== window.localStorage) return;
  } catch {
    return;
  }
  const previous = JSON.stringify(cachedItems);
  latestSnapshot();
  if (JSON.stringify(cachedItems) === previous) return;
  for (const listener of listeners) listener();
}

function subscribe(listener: () => void): () => void {
  if (listeners.size === 0) {
    window.addEventListener("storage", onCartStorage);
    // A tab can be inactive between subscriptions; refresh before observing it.
    latestSnapshot();
  }
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
    if (listeners.size === 0) window.removeEventListener("storage", onCartStorage);
  };
}

function commit(next: CartItem[]) {
  cachedItems = next;
  try {
    // Purchased-order markers and the remaining cart are persisted together.
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify({
      items: next,
      completed_order_ids: Array.from(completedOrderIds),
    }));
  } catch {
    // Storage blocked/full — the cart still works for this session.
  }
  for (const listener of listeners) {
    listener();
  }
}

export function CartProvider({ children }: { children: ReactNode }) {
  const items = useSyncExternalStore(subscribe, getSnapshot, getServerSnapshot);
  const hydrated = useSyncExternalStore(subscribe, () => true, () => false);

  const addItem = useCallback((item: CartInput, quantity = 1) => withCartMutation(() => {
    const current = latestSnapshot();
    const existing = current.find((entry) => entry.variant_id === item.variant_id);
    if (existing) {
      commit(
        current.map((entry) =>
          entry.variant_id === item.variant_id
            ? {
                ...entry,
                unit_price: item.unit_price,
                stock_quantity: item.stock_quantity,
                quantity: Math.max(
                  1,
                  Math.min(entry.quantity + quantity, item.stock_quantity),
                ),
              }
            : entry,
        ),
      );
    } else {
      commit([
        ...current,
        {
          ...item,
          line_id: globalThis.crypto?.randomUUID?.() ?? `${Date.now()}:${Math.random()}`,
          quantity: Math.max(1, Math.min(quantity, item.stock_quantity)),
        },
      ]);
    }
  }), []);

  const removeItem = useCallback((variantId: number) => withCartMutation(() => {
    commit(latestSnapshot().filter((entry) => entry.variant_id !== variantId));
  }), []);

  const updateQuantity = useCallback((variantId: number, quantity: number) => withCartMutation(() => {
    commit(
      latestSnapshot().map((entry) =>
        entry.variant_id === variantId
          ? {
              ...entry,
              quantity: Math.max(1, Math.min(quantity, entry.stock_quantity)),
            }
          : entry,
      ),
    );
  }), []);

  const clear = useCallback(() => withCartMutation(() => {
    latestSnapshot();
    commit([]);
  }), []);

  const captureSnapshot = useCallback((): CartSnapshot => {
    const previous = getSnapshot();
    const latest = latestSnapshot();
    if (JSON.stringify(previous) !== JSON.stringify(latest)) {
      for (const listener of listeners) listener();
    }
    return latest.map((item) => ({ ...item }));
  }, []);

  const reconcileCart = useCallback((lines: CartValidationLine[]) => withCartMutation(() => {
    const current = latestSnapshot();
    let changed = false;
    const next = current.map((item) => {
      const line = lines.find((entry) => entry.variant_id === item.variant_id);
      if (!line) return item;
      const price = line.unit_price === undefined ? item.unit_price : Number(line.unit_price);
      const stock = line.stock_quantity ?? item.stock_quantity;
      if (!Number.isFinite(price) || price < 0 || !Number.isSafeInteger(stock) || stock < 0
        || (price === item.unit_price && stock === item.stock_quantity)) return item;
      changed = true;
      return { ...item, unit_price: price, stock_quantity: stock };
    });
    if (changed) commit(next);
  }), []);

  const completePurchase = useCallback(async (orderId: number, snapshot: CartSnapshot) => {
    const consume = () => {
      const current = latestSnapshot();
      if (completedOrderIds.has(orderId)) return;
      const next = current.flatMap((item) => {
        const purchased = snapshot.find((entry) => entry.variant_id === item.variant_id
          && (entry.line_id ?? `legacy:${entry.variant_id}`) === item.line_id);
        if (!purchased) return [item];
        const quantity = item.quantity - purchased.quantity;
        return quantity > 0 ? [{ ...item, quantity }] : [];
      });
      completedOrderIds.add(orderId);
      commit(next);
    };
    await withCartMutation(consume);
  }, []);

  const value = useMemo<CartContextValue>(() => {
    const totalItems = items.reduce((sum, entry) => sum + entry.quantity, 0);
    const totalPrice = items.reduce(
      (sum, entry) => sum + entry.unit_price * entry.quantity,
      0,
    );
    return {
      items,
      totalItems,
      totalPrice,
      hydrated,
      addItem,
      removeItem,
      updateQuantity,
      clear,
      captureSnapshot,
      reconcileCart,
      completePurchase,
    };
  }, [items, hydrated, addItem, removeItem, updateQuantity, clear, captureSnapshot, reconcileCart, completePurchase]);

  return <CartContext.Provider value={value}>{children}</CartContext.Provider>;
}

export function useCart(): CartContextValue {
  const context = useContext(CartContext);
  if (context === null) {
    throw new Error("useCart must be used within a <CartProvider>.");
  }
  return context;
}
