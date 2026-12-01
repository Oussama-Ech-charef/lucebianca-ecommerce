"use client";

import Image from "next/image";
import Link from "next/link";
import { usePathname, useRouter, useSearchParams } from "next/navigation";
import { Suspense, useEffect, useRef, useState, type ReactNode } from "react";

import { adminRequest, adminTokenExpiry, clearAdminSession, getAdminSession, logoutAdmin } from "@/lib/admin";
import { ApiError } from "@/lib/api";
import { API_URL } from "@/lib/config";
import { useModalDialog } from "@/lib/use-modal-dialog";

/**
 * Protected admin shell.
 *
 * Real route guard (beyond the proxy's cookie-presence check): on mount it
 * verifies the admin JWT against GET /api/admin/auth/me. A missing session,
 * an expired/invalid JWT (401), or a deleted account (404) clears the
 * session + gate cookie and redirects to /admin/login. Cookie presence
 * alone never grants access — the API verifies the JWT on every request.
 */

type NavItem = {
  label: string;
  href: string;
  icon: (props: { className?: string }) => ReactNode;
  defaultTab?: string;
  children?: { label: string; href: string; tab: string }[];
};

const ADMIN_GROUPS: { title: string; items: NavItem[] }[] = [
  {
    title: "Overview",
    items: [
      { label: "Dashboard", href: "/admin/dashboard", icon: DashboardIcon },
    ],
  },
  {
    title: "Sales",
    items: [
      { label: "Orders", href: "/admin/orders", icon: OrdersIcon },
      { label: "Customers", href: "/admin/customers", icon: CustomersIcon },
      { label: "Coupons", href: "/admin/coupons", icon: CouponsIcon },
    ],
  },
  {
    title: "Catalog",
    items: [
      { label: "Products", href: "/admin/products", icon: ProductsIcon },
      {
        label: "Catalog",
        href: "/admin/categories",
        icon: CatalogIcon,
        defaultTab: "categories",
        children: [
          { label: "Categories", href: "/admin/categories", tab: "categories" },
          { label: "Sizes", href: "/admin/categories?tab=sizes", tab: "sizes" },
          { label: "Colors", href: "/admin/categories?tab=colors", tab: "colors" },
        ],
      },
    ],
  },
  {
    title: "Engagement",
    items: [
      { label: "Reviews", href: "/admin/reviews", icon: ReviewsIcon },
      { label: "Messages", href: "/admin/messages", icon: MessagesIcon },
    ],
  },
  {
    title: "System",
    items: [
      {
        label: "Settings",
        href: "/admin/settings",
        icon: SettingsIcon,
        defaultTab: "store",
        children: [
          { label: "Store Info", href: "/admin/settings", tab: "store" },
          { label: "Shipping", href: "/admin/settings?tab=shipping", tab: "shipping" },
          { label: "Size Guide", href: "/admin/settings?tab=sizes", tab: "sizes" },
          { label: "Payments", href: "/admin/settings?tab=payments", tab: "payments" },
          { label: "Notifications", href: "/admin/settings?tab=notifications", tab: "notifications" },
          { label: "Accounts", href: "/admin/settings?tab=accounts", tab: "accounts" },
        ],
      },
    ],
  },
];

const ADMIN_SECTIONS = ADMIN_GROUPS.flatMap((group) => group.items);

export default function AdminShell({ children }: { children: ReactNode }) {
  const router = useRouter();
  const pathname = usePathname();
  const [loggingOut, setLoggingOut] = useState(false);
  const [logoutError, setLogoutError] = useState<string | null>(null);
  const [collapsed, setCollapsed] = useState(false);
  const [hoveredGroup, setHoveredGroup] = useState<string | null>(null);
  const [expandedGroups, setExpandedGroups] = useState<Record<string, boolean>>({});
  const hoverTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

  function scheduleHoverGroup(href: string | null, delayMs: number) {
    if (hoverTimerRef.current) clearTimeout(hoverTimerRef.current);
    hoverTimerRef.current = setTimeout(() => {
      setHoveredGroup(href);
    }, delayMs);
  }

  function closeGroupMenus(href: string) {
    if (hoverTimerRef.current) clearTimeout(hoverTimerRef.current);
    setHoveredGroup(null);
    setExpandedGroups((prev) => ({ ...prev, [href]: false }));
  }
  const [mobileState, setMobileState] = useState<{ path: string; open: boolean }>({
    path: pathname,
    open: false,
  });
  const mobileOpen = mobileState.path === pathname && mobileState.open;
  const setMobileOpen = (value: boolean | ((prev: boolean) => boolean)) => {
    setMobileState((prev) => {
      const current = prev.path === pathname && prev.open;
      const next = typeof value === "function" ? (value as (p: boolean) => boolean)(current) : value;
      return { path: pathname, open: next };
    });
  };

  const mobileContainerRef = useRef<HTMLDivElement | null>(null);
  const mobileDialogRef = useRef<HTMLElement | null>(null);

  useModalDialog<HTMLElement>({
    open: mobileOpen,
    onClose: () => setMobileOpen(false),
    containerRef: mobileContainerRef,
    dialogRef: mobileDialogRef,
  });

  useEffect(() => {
    let cancelled = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let checkedToken: string | null = null;
    function checkSession() {
      if (timer) clearTimeout(timer);
      const session = getAdminSession();
      if (!session) {
        clearAdminSession();
        router.replace("/admin/login");
        return;
      }
      const expiry = adminTokenExpiry(session.token);
      if (expiry === null || expiry <= Date.now()) {
        if (getAdminSession()?.token === session.token) {
          clearAdminSession();
          router.replace("/admin/login");
        }
        return;
      }
      timer = setTimeout(checkSession, Math.min(expiry - Date.now(), 2147483647));
      if (checkedToken === session.token) return;
      checkedToken = session.token;
      fetch(`${API_URL}/api/admin/auth/me`, { headers: { Authorization: `Bearer ${session.token}` } })
        .then((response) => {
          if (!cancelled && getAdminSession()?.token === session.token && (response.status === 401 || response.status === 404)) {
            clearAdminSession();
            router.replace("/admin/login");
          }
        })
        .catch(() => { /* Keep the session on a transient network failure. */ });
    }
    checkSession();
    window.addEventListener("focus", checkSession);
    window.addEventListener("storage", checkSession);
    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
      window.removeEventListener("focus", checkSession);
      window.removeEventListener("storage", checkSession);
    };
  }, [router]);

  // The mobile drawer is hidden at md+; close it on that breakpoint so the
  // hidden panel cannot keep the body scroll-locked.
  useEffect(() => {
    const media = window.matchMedia("(min-width: 768px)");
    function onBreakpointChange() {
      if (!media.matches) return;
      setMobileState((prev) => (prev.open ? { ...prev, open: false } : prev));
    }
    media.addEventListener("change", onBreakpointChange);
    return () => media.removeEventListener("change", onBreakpointChange);
  }, []);

  async function handleLogout() {
    if (loggingOut) return;
    setLoggingOut(true);
    setLogoutError(null);
    try {
      const session = getAdminSession();
      if (session) await logoutAdmin(session.token);
      clearAdminSession();
      router.replace("/admin/login");
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        clearAdminSession();
        router.replace("/admin/login");
      } else {
        setLogoutError("Could not end your session. Please retry logging out.");
      }
    } finally { setLoggingOut(false); }
  }

  const isActive = (href: string) =>
    pathname === href || pathname.startsWith(`${href}/`);

  const activeSection = ADMIN_SECTIONS.find((section) => isActive(section.href))?.label ?? "Admin";

  return (
    <div className="flex min-h-screen bg-neutral-50 text-neutral-900">
      {/* Desktop collapsible light sidebar */}
      <aside
        className={`hidden md:flex md:flex-col md:sticky md:top-0 md:h-screen md:shrink-0 border-r border-neutral-200 bg-white transition-[width] duration-200 ${
          collapsed ? "w-[72px]" : "w-64"
        }`}
      >
        <div
          className={`flex h-16 items-center border-b border-neutral-200 ${
            collapsed ? "justify-center px-2" : "justify-between px-4"
          }`}
        >
          {!collapsed && (
            <Link
              href="/admin/dashboard"
              className="flex items-center gap-2.5 min-w-0 py-1"
              aria-label="Luce Bianca Admin dashboard"
            >
              <Image
                src="/logo.png"
                alt=""
                width={126}
                height={84}
                priority
                className="h-8 w-auto shrink-0"
              />
              <span className="flex flex-col leading-none truncate">
                <span className="font-serif text-sm font-medium text-neutral-900">
                  Luce Bianca
                </span>
                <span className="text-[10px] uppercase tracking-[0.25em] text-neutral-500">
                  Admin
                </span>
              </span>
            </Link>
          )}
          <button
            type="button"
            onClick={() => setCollapsed((prev) => !prev)}
            aria-label={collapsed ? "Expand sidebar" : "Collapse sidebar"}
            aria-expanded={!collapsed}
            title={collapsed ? "Expand sidebar" : "Collapse sidebar"}
            className="flex h-8 w-8 items-center justify-center rounded-md text-neutral-500 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
          >
            <SidebarToggleIcon collapsed={collapsed} />
          </button>
        </div>

        <nav
          aria-label="Admin sections"
          className={`flex-1 px-3 py-4 space-y-5 ${collapsed ? "overflow-visible" : "overflow-y-auto"}`}
        >
          {ADMIN_GROUPS.map((group) => (
            <div key={group.title}>
              {!collapsed && (
                <p className="mb-1.5 px-2.5 text-[11px] font-medium uppercase tracking-[0.14em] text-neutral-400">
                  {group.title}
                </p>
              )}
              <ul className="space-y-1">
                {group.items.map((item) => {
                  const active = isActive(item.href);
                  const Icon = item.icon;
                  const hasChildren = Boolean(item.children?.length);
                  const isHovered = hoveredGroup === item.href;
                  const showChildren =
                    hasChildren && !collapsed && (Boolean(expandedGroups[item.href]) || isHovered);
                  const showFlyout = hasChildren && collapsed && isHovered;

                  return (
                    <li
                      key={item.href}
                      className="relative"
                      onMouseEnter={() => {
                        if (hasChildren) scheduleHoverGroup(item.href, 120);
                      }}
                      onMouseLeave={() => {
                        if (hasChildren) scheduleHoverGroup(null, 220);
                      }}
                    >
                      <div className="flex items-center gap-1">
                        <Link
                          href={item.href}
                          aria-current={active ? "page" : undefined}
                          title={collapsed && !hasChildren ? item.label : undefined}
                          onClick={() => {
                            if (hasChildren) closeGroupMenus(item.href);
                          }}
                          className={`flex flex-1 items-center gap-3 rounded-lg px-2.5 py-2 text-sm font-medium transition-colors ${
                            collapsed ? "justify-center" : ""
                          } ${
                            active
                              ? "bg-neutral-900 text-white"
                              : "text-neutral-600 hover:bg-neutral-100 hover:text-neutral-900"
                          }`}
                        >
                          <Icon className="h-4 w-4 shrink-0" />
                          {!collapsed && (
                            <span className="flex min-w-0 flex-1 items-center justify-between gap-2">
                              <span className="truncate">{item.label}</span>
                              {hasChildren && active && !showChildren && item.children && (
                                <Suspense fallback={null}>
                                  <ActiveTabBadge
                                    items={item.children}
                                    defaultTab={item.defaultTab ?? ""}
                                  />
                                </Suspense>
                              )}
                            </span>
                          )}
                        </Link>
                        {hasChildren && !collapsed && (
                          <button
                            type="button"
                            onClick={() =>
                              setExpandedGroups((prev) => ({
                                ...prev,
                                [item.href]: !showChildren,
                              }))
                            }
                            aria-label={
                              showChildren
                                ? `Collapse ${item.label} sub-links`
                                : `Expand ${item.label} sub-links`
                            }
                            aria-expanded={showChildren}
                            className="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-neutral-400 transition-colors hover:bg-neutral-100 hover:text-neutral-900"
                          >
                            <ChevronIcon open={showChildren} />
                          </button>
                        )}
                      </div>

                      {hasChildren && !collapsed && item.children && (
                        <div
                          className={`grid transition-all duration-300 ease-in-out ${
                            showChildren ? "grid-rows-[1fr] opacity-100" : "grid-rows-[0fr] opacity-0 pointer-events-none"
                          }`}
                          aria-hidden={!showChildren}
                        >
                          <div className="overflow-hidden">
                            <Suspense fallback={null}>
                              <NavSubLinks
                                items={item.children}
                                activeParent={active}
                                defaultTab={item.defaultTab ?? ""}
                                onSelect={() => closeGroupMenus(item.href)}
                              />
                            </Suspense>
                          </div>
                        </div>
                      )}

                      {showFlyout && item.children && (
                        <div className="absolute left-full top-0 z-50 ml-1 w-48 rounded-xl border border-neutral-200 bg-white p-2 shadow-lg transition-opacity duration-200">
                          <p className="px-2.5 py-1 text-[11px] font-semibold uppercase tracking-wider text-neutral-400">
                            {item.label}
                          </p>
                          <Suspense fallback={null}>
                            <NavSubLinks
                              items={item.children}
                              activeParent={active}
                              defaultTab={item.defaultTab ?? ""}
                              flyout
                              onSelect={() => closeGroupMenus(item.href)}
                            />
                          </Suspense>
                        </div>
                      )}
                    </li>
                  );
                })}
              </ul>
            </div>
          ))}
        </nav>

        <div className="border-t border-neutral-200 p-3 space-y-1">
          <Link
            href="/"
            title={collapsed ? "View Store" : undefined}
            className={`flex items-center gap-3 rounded-lg px-2.5 py-2 text-sm font-medium text-neutral-600 transition-colors hover:bg-neutral-100 hover:text-neutral-900 ${
              collapsed ? "justify-center" : ""
            }`}
          >
            <ExternalStoreIcon className="h-4 w-4 shrink-0" />
            {!collapsed && <span>View Store</span>}
          </Link>
          <button
            type="button"
            onClick={handleLogout}
            disabled={loggingOut}
            title={collapsed ? "Log out" : undefined}
            className={`flex w-full items-center gap-3 rounded-lg px-2.5 py-2 text-sm font-medium text-neutral-600 transition-colors hover:bg-neutral-100 hover:text-neutral-900 disabled:opacity-50 ${
              collapsed ? "justify-center" : ""
            }`}
          >
            <LogoutIcon className="h-4 w-4 shrink-0" />
            {!collapsed && <span>{loggingOut ? "Logging out..." : "Log out"}</span>}
          </button>
        </div>
      </aside>

      {/* Main content column */}
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-40 border-b border-neutral-200 bg-white/95 backdrop-blur">
          <div className="flex h-16 items-center justify-between px-4 sm:px-6 lg:px-8">
            <div className="flex items-center gap-3 min-w-0">
              <Link
                href="/admin/dashboard"
                className="flex items-center gap-2 py-1 min-w-0 md:hidden"
                aria-label="Luce Bianca Admin dashboard"
              >
                <Image
                  src="/logo.png"
                  alt=""
                  width={126}
                  height={84}
                  priority
                  className="h-8 w-auto shrink-0"
                />
                <span className="flex flex-col leading-none">
                  <span className="font-serif text-sm font-medium text-neutral-900">
                    Luce Bianca
                  </span>
                  <span className="text-[10px] uppercase tracking-[0.2em] text-neutral-500">
                    Admin
                  </span>
                </span>
              </Link>
              <div className="hidden md:flex items-center gap-2 text-sm">
                <span className="text-neutral-400">Admin</span>
                <span className="text-neutral-300">/</span>
                <span className="font-medium text-neutral-900">{activeSection}</span>
              </div>
            </div>

            <div className="flex items-center gap-2">
              <AdminNotifications />
              <Link
                href="/"
                className="hidden rounded-md border border-neutral-200 px-3 py-1.5 text-sm font-medium text-neutral-600 transition-colors hover:border-neutral-900 hover:text-neutral-900 md:inline-flex"
              >
                View Store
              </Link>
              <button
                type="button"
                onClick={handleLogout}
                disabled={loggingOut}
                className="hidden rounded-md border border-neutral-300 px-3 py-1.5 text-sm font-medium text-neutral-700 transition-colors hover:border-neutral-900 hover:text-neutral-900 disabled:opacity-50 md:inline-flex"
              >
                Log out
              </button>
              <button
                type="button"
                aria-label={mobileOpen ? "Close menu" : "Open menu"}
                aria-expanded={mobileOpen}
                onClick={() => setMobileOpen((open) => !open)}
                className="flex h-10 w-10 items-center justify-center rounded-[4px] text-neutral-700 transition-colors hover:bg-neutral-100 hover:text-neutral-900 md:hidden"
              >
                {mobileOpen ? <CloseIcon /> : <MenuIcon />}
              </button>
            </div>
          </div>
        </header>

        {mobileOpen ? (
          <div
            ref={mobileContainerRef}
            className="fixed inset-0 z-[60] md:hidden"
          >
            <button
              type="button"
              aria-label="Close menu"
              aria-hidden="true"
              tabIndex={-1}
              onClick={() => setMobileOpen(false)}
              className="absolute inset-0 bg-black/40"
            />
            <nav
              ref={mobileDialogRef}
              aria-label="Mobile admin"
              role="dialog"
              aria-modal="true"
              tabIndex={-1}
              className="absolute bottom-0 right-0 top-0 flex w-72 max-w-[80%] flex-col overflow-y-auto bg-white p-6 shadow-xl"
            >
              <div className="flex items-center justify-between gap-2">
                <Link
                  href="/admin/dashboard"
                  onClick={() => setMobileOpen(false)}
                  className="flex items-center gap-2"
                  aria-label="Luce Bianca Admin dashboard"
                >
                  <Image
                    src="/logo.png"
                    alt=""
                    width={126}
                    height={84}
                    className="h-8 w-auto"
                  />
                  <span className="flex flex-col leading-none">
                    <span className="font-serif text-sm font-medium text-neutral-900">
                      Luce Bianca
                    </span>
                    <span className="text-[10px] uppercase tracking-[0.2em] text-neutral-500">
                      Admin
                    </span>
                  </span>
                </Link>
                <button
                  type="button"
                  aria-label="Close menu"
                  onClick={() => setMobileOpen(false)}
                  className="rounded-[4px] p-1 text-neutral-700"
                >
                  <CloseIcon />
                </button>
              </div>
              <div className="mt-6 flex flex-col gap-5">
                {ADMIN_GROUPS.map((group) => (
                  <div key={group.title}>
                    <p className="mb-2 text-[11px] font-medium uppercase tracking-[0.14em] text-neutral-400">
                      {group.title}
                    </p>
                    <div className="flex flex-col gap-1">
                      {group.items.map((section) => {
                        const active = isActive(section.href);
                        const Icon = section.icon;
                        return (
                          <div key={section.href}>
                            <Link
                              href={section.href}
                              onClick={() => setMobileOpen(false)}
                              aria-current={active ? "page" : undefined}
                              className={`flex items-center gap-3 rounded-lg px-3 py-2 text-base font-medium ${
                                active
                                  ? "bg-neutral-900 text-white"
                                  : "text-neutral-700 hover:bg-neutral-100"
                              }`}
                            >
                              <Icon className="h-4 w-4 shrink-0" />
                              <span>{section.label}</span>
                            </Link>
                            {section.children && (
                              <div className="mt-1 ml-6 flex flex-col gap-1 border-l border-neutral-200 pl-3">
                                {section.children.map((sub) => (
                                  <Link
                                    key={sub.href}
                                    href={sub.href}
                                    onClick={() => setMobileOpen(false)}
                                    className="rounded-md px-2 py-1 text-sm text-neutral-600 hover:bg-neutral-100 hover:text-neutral-900"
                                  >
                                    {sub.label}
                                  </Link>
                                ))}
                              </div>
                            )}
                          </div>
                        );
                      })}
                    </div>
                  </div>
                ))}
              </div>
              <div className="mt-8 flex flex-col gap-2 border-t border-neutral-200 pt-4">
                <Link
                  href="/"
                  onClick={() => setMobileOpen(false)}
                  className="rounded-md border border-neutral-200 px-4 py-2 text-center text-sm font-medium text-neutral-700 transition-colors hover:border-neutral-900 hover:text-neutral-900"
                >
                  View Store
                </Link>
                <button
                  type="button"
                  onClick={handleLogout}
                  disabled={loggingOut}
                  className="rounded-md border border-neutral-300 px-4 py-2 text-sm font-medium text-neutral-700 transition-colors hover:border-neutral-900 hover:text-neutral-900"
                >
                  Log out
                </button>
              </div>
              <p className="mt-6 text-xs uppercase tracking-[0.3em] text-neutral-400">
                Luce Bianca
              </p>
            </nav>
          </div>
        ) : null}

        <main className="mx-auto w-full max-w-7xl flex-1 px-4 py-6 sm:px-6 sm:py-8">
          {logoutError ? <p role="alert" className="mb-4 text-sm text-red-700">{logoutError}</p> : null}
          {children}
        </main>
      </div>
    </div>
  );
}

function ActiveTabBadge({
  items,
  defaultTab,
}: {
  items: { label: string; href: string; tab: string }[];
  defaultTab: string;
}) {
  const searchParams = useSearchParams();
  const tabParam = searchParams.get("tab");
  const currentTab = items.some((item) => item.tab === tabParam) ? tabParam : defaultTab;
  const activeItem = items.find((item) => item.tab === currentTab);
  if (!activeItem) return null;
  return (
    <span className="shrink-0 rounded bg-white/15 px-1.5 py-0.5 text-[10px] font-medium text-neutral-200">
      {activeItem.label}
    </span>
  );
}

function NavSubLinks({
  items,
  activeParent,
  defaultTab,
  flyout = false,
  onSelect,
}: {
  items: { label: string; href: string; tab: string }[];
  activeParent: boolean;
  defaultTab: string;
  flyout?: boolean;
  onSelect?: () => void;
}) {
  const searchParams = useSearchParams();
  const tabParam = searchParams.get("tab");
  const currentTab = items.some((item) => item.tab === tabParam) ? tabParam : defaultTab;

  return (
    <ul className={flyout ? "mt-1 space-y-0.5" : "mt-1 ml-5 space-y-0.5 border-l border-neutral-200 pl-3"}>
      {items.map((sub) => {
        const subActive = activeParent && currentTab === sub.tab;
        return (
          <li key={sub.href}>
            <Link
              href={sub.href}
              onClick={onSelect}
              className={`block rounded-md px-2.5 py-1.5 text-xs font-medium transition-colors ${
                subActive
                  ? "bg-neutral-100 text-neutral-900"
                  : "text-neutral-500 hover:bg-neutral-50 hover:text-neutral-900"
              }`}
            >
              {sub.label}
            </Link>
          </li>
        );
      })}
    </ul>
  );
}

type NotificationEntry = {
  id: string;
  title: string;
  subtitle: string;
  href: string;
  kind: "order" | "message" | "review";
};

async function fetchNotificationsPayload(): Promise<{
  counts: { orders: number; messages: number; reviews: number };
  items: NotificationEntry[];
} | null> {
  const session = getAdminSession();
  if (!session) return null;
  const [ordersRes, messagesRes, reviewsRes] = await Promise.allSettled([
    adminRequest("/api/admin/orders?status=pending&per_page=5", session),
    adminRequest("/api/admin/messages?per_page=5", session),
    adminRequest("/api/admin/reviews?status=pending&per_page=5", session),
  ]);
  const nextItems: NotificationEntry[] = [];
  let ordersCount = 0;
  let messagesCount = 0;
  let reviewsCount = 0;

  if (ordersRes.status === "fulfilled" && ordersRes.value.ok) {
    const json = (await ordersRes.value.json().catch(() => null)) as {
      data?: Array<{ id: number; customer_name?: string; total_amount?: string | number }>;
      meta?: { total?: number };
    } | null;
    const rows = Array.isArray(json?.data) ? json.data : [];
    ordersCount = typeof json?.meta?.total === "number" ? json.meta.total : rows.length;
    for (const row of rows.slice(0, 4)) {
      nextItems.push({
        id: `order-${row.id}`,
        title: `Pending order #${row.id}`,
        subtitle: row.customer_name ? `${row.customer_name}` : "Awaiting processing",
        href: "/admin/orders",
        kind: "order",
      });
    }
  }

  if (messagesRes.status === "fulfilled" && messagesRes.value.ok) {
    const json = (await messagesRes.value.json().catch(() => null)) as {
      data?: Array<{ id: number; name?: string; subject?: string; status?: string; is_read?: number | boolean }>;
      meta?: { total?: number };
    } | null;
    const rows = Array.isArray(json?.data) ? json.data : [];
    const unreadRows = rows.filter(
      (row) => row.status === "new" || row.status === "unread" || row.is_read === 0 || row.is_read === false
    );
    const relevant = unreadRows.length > 0 ? unreadRows : rows;
    messagesCount = unreadRows.length > 0 ? unreadRows.length : 0;
    for (const row of relevant.slice(0, 3)) {
      nextItems.push({
        id: `msg-${row.id}`,
        title: row.subject || `Message from ${row.name || "Customer"}`,
        subtitle: row.name ? `From ${row.name}` : "Customer message",
        href: "/admin/messages",
        kind: "message",
      });
    }
  }

  if (reviewsRes.status === "fulfilled" && reviewsRes.value.ok) {
    const json = (await reviewsRes.value.json().catch(() => null)) as {
      data?: Array<{ id: number; author_name?: string; rating?: number; product_name?: string }>;
      meta?: { total?: number };
    } | null;
    const rows = Array.isArray(json?.data) ? json.data : [];
    reviewsCount = typeof json?.meta?.total === "number" ? json.meta.total : rows.length;
    for (const row of rows.slice(0, 3)) {
      nextItems.push({
        id: `rev-${row.id}`,
        title: `Pending review${row.rating ? ` (${row.rating}★)` : ""}`,
        subtitle: row.product_name || row.author_name || "Awaiting moderation",
        href: "/admin/reviews",
        kind: "review",
      });
    }
  }

  return {
    counts: { orders: ordersCount, messages: messagesCount, reviews: reviewsCount },
    items: nextItems,
  };
}

function AdminNotifications() {
  const [open, setOpen] = useState(false);
  const [loading, setLoading] = useState(false);
  const [items, setItems] = useState<NotificationEntry[]>([]);
  const [counts, setCounts] = useState({ orders: 0, messages: 0, reviews: 0 });
  const containerRef = useRef<HTMLDivElement | null>(null);

  async function refreshNotifications() {
    setLoading(true);
    try {
      const payload = await fetchNotificationsPayload();
      if (payload) {
        setCounts(payload.counts);
        setItems(payload.items);
      }
    } catch {
      /* Keep existing notifications on transient error. */
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    let cancelled = false;
    fetchNotificationsPayload()
      .then((payload) => {
        if (!cancelled && payload) {
          setCounts(payload.counts);
          setItems(payload.items);
        }
      })
      .catch(() => {
        /* Keep existing notifications on transient error. */
      });
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (!open) return;
    function onPointerDown(event: MouseEvent) {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) {
        setOpen(false);
      }
    }
    function onKeyDown(event: KeyboardEvent) {
      if (event.key === "Escape") setOpen(false);
    }
    document.addEventListener("mousedown", onPointerDown);
    document.addEventListener("keydown", onKeyDown);
    return () => {
      document.removeEventListener("mousedown", onPointerDown);
      document.removeEventListener("keydown", onKeyDown);
    };
  }, [open]);

  const totalCount = counts.orders + counts.messages + counts.reviews;

  return (
    <div ref={containerRef} className="relative">
      <button
        type="button"
        onClick={() => {
          const next = !open;
          setOpen(next);
          if (next) refreshNotifications();
        }}
        aria-label="Notifications"
        aria-expanded={open}
        className="relative flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 bg-white text-neutral-600 transition-colors hover:border-neutral-900 hover:text-neutral-900"
      >
        <BellIcon className="h-4 w-4" />
        {totalCount > 0 && (
          <span className="absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-full bg-neutral-900 px-1 text-[10px] font-semibold text-white">
            {totalCount > 99 ? "99+" : totalCount}
          </span>
        )}
      </button>

      {open && (
        <div
          role="region"
          aria-label="Admin notifications"
          className="absolute right-0 z-50 mt-2 w-80 overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-xl"
        >
          <div className="flex items-center justify-between border-b border-neutral-100 px-4 py-3">
            <div>
              <p className="text-sm font-semibold text-neutral-900">Notifications</p>
              <p className="text-[11px] text-neutral-500">
                {counts.orders} pending orders · {counts.messages} unread · {counts.reviews} reviews
              </p>
            </div>
            <button
              type="button"
              onClick={refreshNotifications}
              disabled={loading}
              className="text-xs font-medium text-neutral-500 hover:text-neutral-900 disabled:opacity-50"
            >
              {loading ? "..." : "Refresh"}
            </button>
          </div>

          {items.length === 0 ? (
            <p className="px-4 py-8 text-center text-xs text-neutral-500">
              {loading ? "Loading notifications..." : "You are all caught up."}
            </p>
          ) : (
            <ul className="max-h-72 divide-y divide-neutral-100 overflow-y-auto">
              {items.map((item) => (
                <li key={item.id}>
                  <Link
                    href={item.href}
                    onClick={() => setOpen(false)}
                    className="flex items-start gap-3 px-4 py-2.5 transition-colors hover:bg-neutral-50"
                  >
                    <span
                      className={`mt-1 h-2 w-2 shrink-0 rounded-full ${
                        item.kind === "order"
                          ? "bg-amber-500"
                          : item.kind === "message"
                            ? "bg-blue-500"
                            : "bg-violet-500"
                      }`}
                    />
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-xs font-medium text-neutral-900">{item.title}</p>
                      <p className="truncate text-[11px] text-neutral-500">{item.subtitle}</p>
                    </div>
                  </Link>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </div>
  );
}

function BellIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M13.73 21a2 2 0 0 1-3.46 0" strokeLinecap="round" strokeLinejoin="round" />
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

function SidebarToggleIcon({ collapsed }: { collapsed: boolean }) {
  return (
    <svg
      className="h-4 w-4"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.5}
      aria-hidden="true"
    >
      <rect x="3" y="4" width="18" height="16" rx="2" />
      <path d="M9 4v16" />
      {collapsed ? (
        <path d="m13 9 3 3-3 3" strokeLinecap="round" strokeLinejoin="round" />
      ) : (
        <path d="m16 9-3 3 3 3" strokeLinecap="round" strokeLinejoin="round" />
      )}
    </svg>
  );
}

function ChevronIcon({ open }: { open: boolean }) {
  return (
    <svg
      className={`h-3.5 w-3.5 transition-transform ${open ? "rotate-180" : ""}`}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.75}
      aria-hidden="true"
    >
      <path d="m6 9 6 6 6-6" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function DashboardIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <rect x="3" y="3" width="7" height="9" rx="1" />
      <rect x="14" y="3" width="7" height="5" rx="1" />
      <rect x="14" y="12" width="7" height="9" rx="1" />
      <rect x="3" y="16" width="7" height="5" rx="1" />
    </svg>
  );
}

function OrdersIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M3 6h18M16 10a4 4 0 0 1-8 0" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function CustomersIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" strokeLinecap="round" strokeLinejoin="round" />
      <circle cx="9" cy="7" r="4" />
      <path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function CouponsIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82Z" strokeLinecap="round" strokeLinejoin="round" />
      <circle cx="7" cy="7" r="1.5" fill="currentColor" stroke="none" />
    </svg>
  );
}

function ProductsIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="m7.5 4.27 9 5.15M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z" strokeLinecap="round" strokeLinejoin="round" />
      <path d="m3.3 7 8.7 5 8.7-5M12 22V12" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function CatalogIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M3 6h18M3 12h18M3 18h18" strokeLinecap="round" />
      <circle cx="7" cy="6" r="1.5" fill="currentColor" stroke="none" />
      <circle cx="12" cy="12" r="1.5" fill="currentColor" stroke="none" />
      <circle cx="17" cy="18" r="1.5" fill="currentColor" stroke="none" />
    </svg>
  );
}

function ReviewsIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="m12 2 3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2Z" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function MessagesIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2Z" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function SettingsIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <circle cx="12" cy="12" r="3" />
      <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.77 1 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function ExternalStoreIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6M15 3h6v6M10 14 21 3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function LogoutIcon({ className = "h-4 w-4" }: { className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
