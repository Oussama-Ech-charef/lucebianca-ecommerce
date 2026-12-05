"use client";

import Image from "next/image";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import { useCart } from "@/lib/cart-context";
import { useCustomerSession } from "@/lib/customer-auth";
import { useModalDialog } from "@/lib/use-modal-dialog";
import { fetchProducts, formatPrice } from "@/lib/storefront";
import type { ShopProduct } from "@/lib/types";
import ProductThumbnail from "@/components/product-thumbnail";

// Storefront routes. /wishlist requires a customer session — signed-out
// visitors get a sign-in prompt on that page rather than a hidden link.
const NAV_LINKS = [
  { label: "Shop", href: "/shop" },
  { label: "About", href: "/about" },
  { label: "Contact", href: "/contact" },
  { label: "Wishlist", href: "/wishlist" },
];

type OverlayKey = "mobile" | "search" | "cart";

function usePresence(open: boolean, exitMs = 200) {
  const [prevOpen, setPrevOpen] = useState(open);
  const [exiting, setExiting] = useState(false);

  if (open !== prevOpen) {
    setPrevOpen(open);
    setExiting(!open);
  }

  useEffect(() => {
    if (!exiting) return;
    const timer = setTimeout(() => setExiting(false), exitMs);
    return () => clearTimeout(timer);
  }, [exiting, exitMs]);

  return { rendered: open || exiting, exiting };
}

export default function Header() {
  const pathname = usePathname();
  const router = useRouter();
  // Overlays remember the route they were opened on: navigating anywhere else
  // (link click, back/forward) implicitly closes them — derived, so no
  // close-on-route-change effect is needed.
  const [overlays, setOverlays] = useState<{
    path: string;
    open: Record<OverlayKey, boolean>;
  }>({ path: pathname, open: { mobile: false, search: false, cart: false } });
  const [query, setQuery] = useState("");
  const [searchResults, setSearchResults] = useState<ShopProduct[]>([]);
  const [searchLoading, setSearchLoading] = useState(false);
  const [searchError, setSearchError] = useState<string | null>(null);
  const searchTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const searchRequestRef = useRef(0);

  const { items, totalItems, totalPrice, updateQuantity, removeItem } =
    useCart();
  const customerSession = useCustomerSession();
  // Focus return for the non-modal search panel.
  const lastTriggerRef = useRef<HTMLElement | null>(null);

  const onCurrentRoute = overlays.path === pathname;
  const isOpen = (key: OverlayKey) => onCurrentRoute && overlays.open[key];

  const mobileContainerRef = useRef<HTMLDivElement | null>(null);
  const mobileDialogRef = useRef<HTMLElement | null>(null);
  const cartContainerRef = useRef<HTMLDivElement | null>(null);
  const cartDialogRef = useRef<HTMLDivElement | null>(null);

  useModalDialog<HTMLElement>({
    open: isOpen("mobile"),
    onClose: () => setOpen("mobile", false),
    containerRef: mobileContainerRef,
    dialogRef: mobileDialogRef,
  });
  useModalDialog<HTMLDivElement>({
    open: isOpen("cart"),
    onClose: () => setOpen("cart", false),
    containerRef: cartContainerRef,
    dialogRef: cartDialogRef,
  });
  const searchOpen = isOpen("search");
  const searchPresence = usePresence(searchOpen, 200);
  const mobilePresence = usePresence(isOpen("mobile"), 220);
  const cartPresence = usePresence(isOpen("cart"), 220);

  function setOpen(key: OverlayKey, value: boolean) {
    if (typeof document !== "undefined" && value) {
      const active = document.activeElement;
      if (active instanceof HTMLElement) lastTriggerRef.current = active;
    }
    setOverlays((prev) => ({
      path: pathname,
      open: { ...prev.open, [key]: value },
    }));
  }

  function toggleOverlay(key: OverlayKey) {
    if (typeof document !== "undefined") {
      const active = document.activeElement;
      if (active instanceof HTMLElement) lastTriggerRef.current = active;
    }
    setOverlays((prev) => ({
      path: pathname,
      open: { ...prev.open, [key]: !(prev.path === pathname && prev.open[key]) },
    }));
  }

  function closeAll(restoreFocus = false) {
    setOverlays((prev) => ({
      path: prev.path,
      open: { mobile: false, search: false, cart: false },
    }));
    if (restoreFocus && lastTriggerRef.current) {
      const el = lastTriggerRef.current;
      setTimeout(() => el.focus(), 0);
    }
  }

  // Cancel a pending debounced search when the header unmounts.
  useEffect(
    () => () => {
      if (searchTimerRef.current !== null) {
        clearTimeout(searchTimerRef.current);
      }
    },
    [],
  );

  function resetSearch() {
    if (searchTimerRef.current !== null) {
      clearTimeout(searchTimerRef.current);
      searchTimerRef.current = null;
    }
    searchRequestRef.current += 1;
    setQuery("");
    setSearchResults([]);
    setSearchLoading(false);
    setSearchError(null);
  }

  function openSearch() {
    resetSearch();
    toggleOverlay("search");
    setOpen("cart", false);
  }

  function handleSearchChange(value: string) {
    setQuery(value);

    if (searchTimerRef.current !== null) {
      clearTimeout(searchTimerRef.current);
      searchTimerRef.current = null;
    }

    const term = value.trim();
    const requestId = ++searchRequestRef.current;

    if (term.length < 2) {
      setSearchResults([]);
      setSearchLoading(false);
      setSearchError(null);
      return;
    }

    setSearchLoading(true);
    setSearchError(null);

    searchTimerRef.current = setTimeout(() => {
      fetchProducts({ search: term, per_page: "6" })
        .then((response) => {
          if (requestId !== searchRequestRef.current) return;
          setSearchResults(response.data);
        })
        .catch(() => {
          if (requestId !== searchRequestRef.current) return;
          setSearchResults([]);
          setSearchError("Search is unavailable right now. Please try again.");
        })
        .finally(() => {
          if (requestId !== searchRequestRef.current) return;
          setSearchLoading(false);
        });
    }, 300);
  }

  function submitSearch(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const term = query.trim();
    if (term === "") {
      return;
    }
    closeAll();
    router.push(`/shop?search=${encodeURIComponent(term)}`);
  }

  // Escape closes the non-modal search panel; the modal drawers own their
  // Escape handling inside useModalDialog.
  useEffect(() => {
    if (!searchOpen) return;
    function onKeyDown(event: KeyboardEvent) {
      if (event.key !== "Escape") return;
      setOverlays((prev) => ({
        path: prev.path,
        open: { ...prev.open, search: false },
      }));
      const trigger = lastTriggerRef.current;
      if (trigger) {
        window.setTimeout(() => trigger.focus(), 0);
      }
    }
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [searchOpen]);

  // The mobile drawer is hidden at md+; close it on that breakpoint so the
  // hidden panel cannot keep the body scroll-locked.
  useEffect(() => {
    const media = window.matchMedia("(min-width: 768px)");
    function onBreakpointChange() {
      if (!media.matches) return;
      setOverlays((prev) =>
        prev.open.mobile
          ? { ...prev, open: { ...prev.open, mobile: false } }
          : prev,
      );
    }
    media.addEventListener("change", onBreakpointChange);
    return () => media.removeEventListener("change", onBreakpointChange);
  }, []);

  const isNavLinkActive = (href: string) =>
    pathname === href || pathname.startsWith(`${href}/`);

  return (
    <>
      <header className="sticky top-0 z-40 border-b border-neutral-200 bg-white/95 backdrop-blur">
        <div className="mx-auto flex h-16 max-w-6xl items-center justify-between px-4 sm:px-6 lg:px-8 md:h-20">
          <Link
            href="/"
            onClick={() => closeAll() }
            aria-label="Luce Bianca home"
            className="flex items-center gap-2 py-1 pr-3 sm:pr-4"
          >
            <Image
              src="/logo.png"
              alt=""
              width={126}
              height={84}
              priority
              sizes="(max-width: 768px) 48px, 60px"
              className="h-10 w-auto md:h-12"
            />
            <span className="font-serif text-base font-medium text-neutral-900 truncate max-w-[140px] sm:max-w-[180px] md:max-w-none">
              Luce Bianca
            </span>
          </Link>

          <nav
            aria-label="Main"
            className="hidden items-center gap-8 md:flex"
          >
            {NAV_LINKS.map((link) => {
              const active = isNavLinkActive(link.href);
              return (
                <Link
                  key={link.href}
                  href={link.href}
                  aria-current={active ? "page" : undefined}
                  className={`border-b pb-1 text-sm transition-colors ${
                    active
                      ? "border-neutral-900 font-medium text-neutral-900"
                      : "border-transparent text-neutral-600 hover:border-neutral-300 hover:text-neutral-900"
                  }`}
                >
                  {link.label}
                </Link>
              );
            })}
          </nav>

          <div className="flex items-center gap-1 sm:gap-2">
            <button
              type="button"
              aria-label="Search"
              aria-expanded={isOpen("search")}
              onClick={openSearch}
              className="hidden md:flex h-10 w-10 items-center justify-center rounded-[4px] text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
            >
              <SearchIcon />
            </button>
            {customerSession !== null ? (
              <Link
                href="/account"
                aria-label="My account"
                onClick={() => { setOpen("search", false); setOpen("cart", false); }}
                className="flex h-10 w-10 items-center justify-center rounded-[4px] text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
              >
                <span className="flex h-6 w-6 items-center justify-center rounded-full bg-neutral-900 text-[10px] font-medium uppercase leading-none text-white">
                  {customerSession.user.name.charAt(0)}
                </span>
              </Link>
            ) : (
              <Link
                href="/login"
                aria-label="Sign in"
                onClick={() => { setOpen("search", false); setOpen("cart", false); }}
                className="flex h-10 w-10 items-center justify-center rounded-[4px] text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
              >
                <UserIcon />
              </Link>
            )}
            <button
              type="button"
              aria-label="Open cart"
              aria-expanded={isOpen("cart")}
              onClick={() => { toggleOverlay("cart"); setOpen("search", false); }}
              className="flex h-10 w-10 items-center justify-center rounded-[4px] text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
            >
              <span className="relative inline-block">
                <CartIcon />
                {totalItems > 0 ? (
                  <span className="absolute -right-2 -top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-neutral-900 px-1 text-[10px] font-medium leading-none text-white">
                    {totalItems > 99 ? "99+" : totalItems}
                  </span>
                ) : null}
              </span>
            </button>
            <button
              type="button"
              aria-label={isOpen("mobile") ? "Close menu" : "Open menu"}
              aria-expanded={isOpen("mobile")}
              onClick={() => { toggleOverlay("mobile"); setOpen("search", false); }}
              className="flex h-10 w-10 items-center justify-center rounded-[4px] text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-900 md:hidden"
            >
              {isOpen("mobile") ? <CloseIcon /> : <MenuIcon />}
            </button>
          </div>
        </div>

      </header>

      {searchPresence.rendered ? (
        <div className="fixed inset-0 z-[58]">
          <button
            type="button"
            aria-label="Close search"
            aria-hidden="true"
            tabIndex={-1}
            onClick={() => setOpen("search", false)}
            className={`${searchPresence.exiting ? "cart-backdrop-exit" : "cart-backdrop-enter"} absolute inset-0 bg-black/35 backdrop-blur-[2px]`}
          />
          <div
            role="dialog"
            aria-modal="true"
            aria-label="Search store"
            className={`${searchPresence.exiting ? "search-panel-exit" : "search-panel-enter"} relative border-b border-neutral-200 bg-white shadow-2xl`}
          >
            <div className="mx-auto max-w-3xl px-4 py-6 sm:px-6">
              <form onSubmit={submitSearch} role="search">
                <div className="flex items-center gap-3 rounded-xl border border-neutral-200 bg-neutral-50/70 px-4 py-3 transition-colors focus-within:border-neutral-900 focus-within:bg-white">
                  <SearchIcon className="h-5 w-5 shrink-0 text-neutral-400" />
                  <input
                    autoFocus
                    type="search"
                    value={query}
                    onChange={(event) => handleSearchChange(event.target.value)}
                    placeholder="Search Luce Bianca…"
                    aria-label="Search Luce Bianca"
                    aria-controls="header-search-results"
                    className="w-full bg-transparent text-sm text-neutral-900 placeholder:text-neutral-400 focus:outline-none"
                  />
                  <button
                    type="button"
                    aria-label="Close search"
                    onClick={() => setOpen("search", false)}
                    className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-neutral-500 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
                  >
                    <CloseIcon />
                  </button>
                </div>
              </form>

              <div id="header-search-results" aria-live="polite" className="max-h-[60vh] overflow-y-auto">
                {query.trim().length === 0 ? (
                  <p className="mt-3 text-xs text-neutral-500">
                    Search by product name, description or category.
                  </p>
                ) : query.trim().length < 2 ? (
                  <p className="mt-3 text-xs text-neutral-500">
                    Keep typing to see results.
                  </p>
                ) : searchLoading ? (
                  <p className="mt-3 text-xs text-neutral-500">Searching…</p>
                ) : searchError ? (
                  <p className="mt-3 text-xs text-red-700">{searchError}</p>
                ) : searchResults.length === 0 ? (
                  <p className="mt-3 text-xs text-neutral-500">
                    No products found for “{query.trim()}”.
                  </p>
                ) : (
                  <>
                    <ul className="mt-4 divide-y divide-neutral-100">
                      {searchResults.map((product) => {
                        const sale = product.sale_price;
                        const hasSale =
                          sale !== null &&
                          Number(sale) > 0 &&
                          Number(sale) < Number(product.base_price);
                        const price = hasSale ? sale : product.base_price;
                        const image = product.images[0]?.image_url;
                        return (
                          <li key={product.id}>
                            <Link
                              href={`/product/${product.slug}`}
                              onClick={() => closeAll()}
                              className="flex items-center gap-3.5 rounded-lg px-2 py-2.5 transition-colors hover:bg-neutral-50"
                            >
                              {image ? (
                                <ProductThumbnail
                                  src={image}
                                  alt=""
                                  fallbackText={product.name.charAt(0)}
                                  width={48}
                                  height={48}
                                  imageClassName="h-12 w-12 rounded-md border border-neutral-200 object-cover"
                                  fallbackClassName="flex h-12 w-12 items-center justify-center rounded-md border border-neutral-200 bg-neutral-100 font-serif text-lg text-neutral-300"
                                />
                              ) : (
                                <span className="flex h-12 w-12 items-center justify-center rounded-md border border-neutral-200 bg-neutral-100 font-serif text-lg text-neutral-300">
                                  {product.name.charAt(0)}
                                </span>
                              )}
                              <span className="min-w-0 flex-1">
                                <span className="block truncate font-serif text-sm text-neutral-900">
                                  {product.name}
                                </span>
                                <span className="mt-0.5 block text-xs tabular-nums text-neutral-500">
                                  {formatPrice(price)}
                                </span>
                              </span>
                            </Link>
                          </li>
                        );
                      })}
                    </ul>
                    <Link
                      href={`/shop?search=${encodeURIComponent(query.trim())}`}
                      onClick={() => closeAll()}
                      className="mt-4 inline-flex items-center rounded-lg bg-neutral-900 px-4 py-2 text-xs font-medium text-white transition-colors hover:bg-neutral-800"
                    >
                      View all results
                    </Link>
                  </>
                )}
              </div>
            </div>
          </div>
        </div>
      ) : null}

      {mobilePresence.rendered ? (
        <div
          ref={mobileContainerRef}
          className="fixed inset-0 z-[60] md:hidden"
        >
          <button
            type="button"
            aria-label="Close menu"
            aria-hidden="true"
            tabIndex={-1}
            onClick={() => setOpen("mobile", false)}
            className={`${mobilePresence.exiting ? "cart-backdrop-exit" : "cart-backdrop-enter"} absolute inset-0 bg-black/45 backdrop-blur-[2px]`}
          />
          <nav
            ref={mobileDialogRef}
            aria-label="Mobile"
            role="dialog"
            aria-modal="true"
            tabIndex={-1}
            className={`${mobilePresence.exiting ? "cart-drawer-exit" : "cart-drawer-enter"} absolute bottom-0 right-0 top-0 flex w-80 max-w-[85%] flex-col border-l border-neutral-200 bg-white p-6 shadow-2xl`}
          >
            <div className="flex items-center justify-between border-b border-neutral-200 pb-4">
              <div className="flex flex-col">
                <span className="font-serif text-lg tracking-tight text-neutral-900">
                  Luce Bianca
                </span>
                <span className="text-[10px] uppercase tracking-[0.25em] text-neutral-400">
                  Menu
                </span>
              </div>
              <button
                type="button"
                aria-label="Close menu"
                onClick={() => setOpen("mobile", false)}
                className="flex h-9 w-9 items-center justify-center rounded-full text-neutral-500 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
              >
                <CloseIcon />
              </button>
            </div>
            <div className="mt-6 flex flex-col divide-y divide-neutral-100">
              {NAV_LINKS.map((link) => {
                const active = isNavLinkActive(link.href);
                return (
                  <Link
                    key={link.href}
                    href={link.href}
                    onClick={() => closeAll()}
                    aria-current={active ? "page" : undefined}
                    className={`flex items-center justify-between py-3.5 font-serif text-xl transition-colors ${
                      active
                        ? "text-neutral-900 font-medium"
                        : "text-neutral-700 hover:text-neutral-900"
                    }`}
                  >
                    <span>{link.label}</span>
                    {active ? (
                      <span className="h-1.5 w-1.5 rounded-full bg-neutral-900" aria-hidden="true" />
                    ) : null}
                  </Link>
                );
              })}
            </div>
            <button
              type="button"
              onClick={() => {
                setOpen("mobile", false);
                resetSearch();
                setOpen("search", true);
              }}
              className="mt-6 flex w-full items-center justify-center gap-2.5 rounded-lg border border-neutral-200 bg-neutral-50 px-4 py-3 text-sm font-medium text-neutral-800 transition-colors hover:border-neutral-900 hover:bg-white"
            >
              <SearchIcon className="h-4 w-4" />
              Search collection
            </button>
            <p className="mt-auto border-t border-neutral-100 pt-4 text-center text-[11px] uppercase tracking-[0.28em] text-neutral-400">
              Casual Luxury · Casablanca
            </p>
          </nav>
        </div>
      ) : null}

      {cartPresence.rendered ? (
        <div ref={cartContainerRef} className="fixed inset-0 z-[55]">
          <button
            type="button"
            aria-label="Close cart"
            aria-hidden="true"
            tabIndex={-1}
            onClick={() => setOpen("cart", false)}
            className={`${cartPresence.exiting ? "cart-backdrop-exit" : "cart-backdrop-enter"} absolute inset-0 bg-black/45 backdrop-blur-[2px]`}
          />
          <div
            ref={cartDialogRef}
            role="dialog"
            aria-modal="true"
            aria-label="Shopping cart"
            tabIndex={-1}
            className={`${cartPresence.exiting ? "cart-drawer-exit" : "cart-drawer-enter"} absolute inset-y-0 right-0 flex h-full w-full max-w-md flex-col border-l border-neutral-200 bg-white shadow-2xl`}
          >
            <div className="flex items-center justify-between border-b border-neutral-200 px-6 py-5">
              <div className="flex items-baseline gap-2.5">
                <h2 className="font-serif text-xl tracking-tight text-neutral-900">
                  Your Cart
                </h2>
                {totalItems > 0 && (
                  <span className="rounded-full bg-neutral-100 px-2.5 py-0.5 text-xs font-medium text-neutral-600 tabular-nums">
                    {totalItems} {totalItems === 1 ? "item" : "items"}
                  </span>
                )}
              </div>
              <button
                type="button"
                aria-label="Close cart"
                onClick={() => setOpen("cart", false)}
                className="flex h-9 w-9 items-center justify-center rounded-full text-neutral-500 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
              >
                <CloseIcon />
              </button>
            </div>

            {items.length === 0 ? (
              <div className="flex flex-1 flex-col items-center justify-center px-8 text-center">
                <div className="flex h-14 w-14 items-center justify-center rounded-full bg-neutral-100 text-neutral-500">
                  <CartIcon className="h-6 w-6" />
                </div>
                <p className="mt-5 font-serif text-lg text-neutral-900">
                  Your cart is empty
                </p>
                <p className="mt-1.5 max-w-xs text-sm text-neutral-500">
                  Explore our latest casual luxury pieces and add your favorites here.
                </p>
                <Link
                  href="/shop"
                  onClick={() => setOpen("cart", false)}
                  className="mt-6 inline-flex items-center justify-center rounded-lg bg-neutral-900 px-6 py-3 text-sm font-medium text-white transition-colors hover:bg-neutral-800"
                >
                  Continue shopping
                </Link>
              </div>
            ) : (
              <>
                <div className="flex-1 overflow-y-auto px-6 py-2">
                  <ul className="divide-y divide-neutral-100">
                    {items.map((item) => (
                      <li key={item.variant_id} className="flex gap-4 py-5">
                        <Link
                          href={`/product/${item.product_slug}`}
                          onClick={() => setOpen("cart", false)}
                          className="shrink-0"
                        >
                          {item.image_url ? (
                            <ProductThumbnail
                              src={item.image_url}
                              alt={item.product_name}
                              fallbackText={item.product_name.charAt(0)}
                              width={80}
                              height={80}
                              imageClassName="h-20 w-20 rounded-lg border border-neutral-200 bg-neutral-50 object-cover"
                              fallbackClassName="flex h-20 w-20 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-100 font-serif text-xl text-neutral-300"
                            />
                          ) : (
                            <div className="flex h-20 w-20 items-center justify-center rounded-lg border border-neutral-200 bg-neutral-100 font-serif text-xl text-neutral-300">
                              {item.product_name.charAt(0)}
                            </div>
                          )}
                        </Link>
                        <div className="flex min-w-0 flex-1 flex-col justify-between">
                          <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                              <Link
                                href={`/product/${item.product_slug}`}
                                onClick={() => setOpen("cart", false)}
                                className="block truncate font-serif text-sm font-medium text-neutral-900 hover:underline"
                              >
                                {item.product_name}
                              </Link>
                              <p className="mt-0.5 text-xs text-neutral-500">
                                {item.size} · {item.color}
                              </p>
                            </div>
                            <button
                              type="button"
                              aria-label={`Remove ${item.product_name}`}
                              onClick={() => removeItem(item.variant_id)}
                              className="rounded-md p-1 text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
                            >
                              <CloseIcon />
                            </button>
                          </div>

                          <div className="mt-3 flex items-center justify-between gap-3">
                            <div className="inline-flex items-center rounded-lg border border-neutral-200 bg-white">
                              <button
                                type="button"
                                aria-label={`Decrease ${item.product_name} quantity`}
                                onClick={() =>
                                  updateQuantity(item.variant_id, item.quantity - 1)
                                }
                                disabled={item.quantity <= 1}
                                className="flex h-7 w-7 items-center justify-center text-sm text-neutral-600 transition-colors hover:text-neutral-900 disabled:cursor-not-allowed disabled:text-neutral-300"
                              >
                                −
                              </button>
                              <span
                                className="w-7 text-center text-xs font-medium tabular-nums text-neutral-900"
                                aria-label="Quantity"
                              >
                                {item.quantity}
                              </span>
                              <button
                                type="button"
                                aria-label={`Increase ${item.product_name} quantity`}
                                onClick={() =>
                                  updateQuantity(item.variant_id, item.quantity + 1)
                                }
                                disabled={item.quantity >= item.stock_quantity}
                                className="flex h-7 w-7 items-center justify-center text-sm text-neutral-600 transition-colors hover:text-neutral-900 disabled:cursor-not-allowed disabled:text-neutral-300"
                              >
                                +
                              </button>
                            </div>
                            <div className="text-right">
                              <p className="text-sm font-medium tabular-nums text-neutral-900">
                                {formatPrice(item.unit_price * item.quantity)}
                              </p>
                              {item.quantity > 1 && (
                                <p className="text-[11px] text-neutral-400 tabular-nums">
                                  {formatPrice(item.unit_price)} each
                                </p>
                              )}
                            </div>
                          </div>
                        </div>
                      </li>
                    ))}
                  </ul>
                </div>
                <div className="border-t border-neutral-200 bg-neutral-50/80 px-6 py-5">
                  <div className="flex items-baseline justify-between">
                    <span className="text-sm font-medium text-neutral-600">Subtotal</span>
                    <span className="font-serif text-xl font-medium tabular-nums text-neutral-900">
                      {formatPrice(totalPrice)}
                    </span>
                  </div>
                  <p className="mt-1 text-xs text-neutral-500">
                    Shipping and promo codes calculated at checkout.
                  </p>
                  <Link
                    href="/checkout"
                    onClick={() => setOpen("cart", false)}
                    className="mt-4 block rounded-lg bg-neutral-900 px-4 py-3.5 text-center text-sm font-medium text-white shadow-xs transition-colors hover:bg-neutral-800"
                  >
                    Checkout
                  </Link>
                  <Link
                    href="/cart"
                    onClick={() => setOpen("cart", false)}
                    className="mt-2.5 block text-center text-xs font-medium text-neutral-600 underline underline-offset-4 transition-colors hover:text-neutral-900"
                  >
                    View full cart
                  </Link>
                </div>
              </>
            )}
          </div>
        </div>
      ) : null}
    </>
  );
}

function SearchIcon({ className = "h-5 w-5" }: { className?: string }) {
  return (
    <svg
      className={className}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.5}
      aria-hidden="true"
    >
      <circle cx="11" cy="11" r="7" />
      <path d="m21 21-4.3-4.3" strokeLinecap="round" />
    </svg>
  );
}

function CartIcon({ className = "h-5 w-5" }: { className?: string }) {
  return (
    <svg
      className={className}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.5}
      aria-hidden="true"
    >
      <path d="M6.5 7h11l1.2 12.5a1.5 1.5 0 0 1-1.5 1.5H6.8a1.5 1.5 0 0 1-1.5-1.5L6.5 7Z" />
      <path d="M9 9V6a3 3 0 0 1 6 0v3" />
    </svg>
  );
}

function UserIcon({ className = "h-5 w-5" }: { className?: string }) {
  return (
    <svg
      className={className}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.5}
      aria-hidden="true"
    >
      <circle cx="12" cy="8" r="4" />
      <path d="M4.5 20a7.5 7.5 0 0 1 15 0" strokeLinecap="round" />
    </svg>
  );
}

function MenuIcon() {
  return (
    <svg
      className="h-5 w-5"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.5}
      aria-hidden="true"
    >
      <path d="M4 7h16M4 12h16M4 17h16" strokeLinecap="round" />
    </svg>
  );
}

function CloseIcon() {
  return (
    <svg
      className="h-5 w-5"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.5}
      aria-hidden="true"
    >
      <path d="m6 6 12 12M18 6 6 18" strokeLinecap="round" />
    </svg>
  );
}
