"use client";

import { useRouter, useSearchParams } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import {
  adminRequest,
  clearAdminSession,
  getAdminSession,
} from "@/lib/admin";
import { useModalDialog } from "@/lib/use-modal-dialog";

type Customer = {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  email_verified: number;
  created_at: string;
};

type PaginationMeta = {
  page: number;
  per_page: number;
  total: number;
  pages: number;
};

type CustomersResponse = {
  data: Customer[];
  meta: PaginationMeta;
};

type Subscriber = {
  id: number;
  email: string;
  subscribed_at: string;
};

type SubscribersResponse = {
  data: Subscriber[];
  meta: PaginationMeta;
};

type CustomerDetail = Customer & {
  orders: { id: number; customer_name: string; total_amount: string; status: string; payment_status: string; payment_method: string; created_at: string }[];
  orders_meta?: PaginationMeta;
};

export default function CustomersClient() {
  const router = useRouter();
  const searchParams = useSearchParams();
  const activeTab: "customers" | "subscribers" =
    searchParams.get("tab") === "subscribers" ? "subscribers" : "customers";

  function setActiveTab(tab: "customers" | "subscribers") {
    const target = tab === "customers" ? "/admin/customers" : "/admin/customers?tab=subscribers";
    router.replace(target, { scroll: false });
  }

  const [customers, setCustomers] = useState<Customer[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);

  const [subscribers, setSubscribers] = useState<Subscriber[]>([]);
  const [subLoading, setSubLoading] = useState(true);
  const [subError, setSubError] = useState<string | null>(null);
  const [subPage, setSubPage] = useState(1);
  const [subMeta, setSubMeta] = useState<PaginationMeta | null>(null);

  const [viewCustomer, setViewCustomer] = useState<CustomerDetail | null>(null);
  const [viewLoading, setViewLoading] = useState(false);
  const [viewError, setViewError] = useState<string | null>(null);
  const viewRequest = useRef(0);

  useEffect(() => {
    async function fetchCustomers(pageNum: number) {
      setLoading(true);
      setError(null);

      try {
        const session = getAdminSession();
        if (session === null) {
          setError("Your session has expired. Please sign in again.");
          clearAdminSession();
          router.replace("/admin/login");
          setLoading(false);
          return;
        }

        const response = await adminRequest(
          `/api/admin/customers?page=${pageNum}&per_page=20`,
          session,
        );

        if (response.status === 401) {
          setError("Your session has expired. Please sign in again.");
          clearAdminSession();
          router.replace("/admin/login");
          return;
        }

        if (!response.ok) {
          throw new Error("Failed to fetch customers");
        }

        const result: CustomersResponse = await response.json();
        setCustomers(result.data);
        setMeta(result.meta);
      } catch (err) {
        setError(err instanceof Error ? err.message : "Failed to load customers");
      } finally {
        setLoading(false);
      }
    }

    fetchCustomers(page);
  }, [page, router]);

  useEffect(() => {
    if (activeTab !== "subscribers") return;

    async function fetchSubscribers(pageNum: number) {
      setSubLoading(true);
      setSubError(null);

      try {
        const session = getAdminSession();
        if (session === null) {
          setSubError("Your session has expired. Please sign in again.");
          clearAdminSession();
          router.replace("/admin/login");
          setSubLoading(false);
          return;
        }

        const response = await adminRequest(
          `/api/admin/customers/subscribers?page=${pageNum}&per_page=20`,
          session,
        );

        if (response.status === 401) {
          setSubError("Your session has expired. Please sign in again.");
          clearAdminSession();
          router.replace("/admin/login");
          return;
        }

        if (!response.ok) {
          throw new Error("Failed to fetch subscribers");
        }

        const result: SubscribersResponse = await response.json();
        setSubscribers(result.data);
        setSubMeta(result.meta);
      } catch (err) {
        setSubError(err instanceof Error ? err.message : "Failed to load subscribers");
      } finally {
        setSubLoading(false);
      }
    }

    fetchSubscribers(subPage);
  }, [activeTab, subPage, router]);

  const isViewOpen = viewCustomer !== null;
  const customerContainerRef = useRef<HTMLDivElement | null>(null);
  const customerDialogRef = useRef<HTMLDivElement | null>(null);

  useModalDialog<HTMLDivElement>({
    open: isViewOpen,
    onClose: closeView,
    containerRef: customerContainerRef,
    dialogRef: customerDialogRef,
  });
  function openView(customer: Customer, ordersPage = 1) {
    const requestId = ++viewRequest.current;
    if (ordersPage === 1) setViewCustomer({ ...customer, orders: [] } as CustomerDetail);
    setViewLoading(true);
    setViewError(null);
    const session = getAdminSession();
    if (session === null) {
      setViewLoading(false);
      return;
    }
    adminRequest(`/api/admin/customers/${customer.id}?orders_page=${ordersPage}&orders_per_page=12`, session)
      .then(async (res) => {
        if (requestId !== viewRequest.current) return;
        if (res.status === 401) { clearAdminSession(); router.replace("/admin/login"); return; }
        if (res.ok) {
          const data = await res.json();
          if (requestId === viewRequest.current) setViewCustomer(data.data);
        } else throw new Error("Could not load this customer's orders. Please try again.");
      })
      .catch(() => { if (requestId === viewRequest.current) setViewError("Could not load this customer's orders. Please try again."); })
      .finally(() => { if (requestId === viewRequest.current) setViewLoading(false); });
  }
  function closeView() {
    viewRequest.current += 1;
    setViewCustomer(null);
  }

  return (
    <div className="p-6">
      <h1 className="text-2xl font-semibold">Customers</h1>
      <p className="mt-1 text-sm text-neutral-500">
        Manage registered customers and storefront newsletter subscribers.
      </p>

      <div className="mt-6 mb-6 -mx-6 overflow-x-auto px-6">
        <div className="flex gap-2 border-b border-neutral-200">
          <button
            type="button"
            onClick={() => setActiveTab("customers")}
            className={`shrink-0 whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium ${
              activeTab === "customers"
                ? "border-neutral-900 text-neutral-900"
                : "border-transparent text-neutral-600 hover:text-neutral-900"
            }`}
          >
            Customers
          </button>
          <button
            type="button"
            onClick={() => setActiveTab("subscribers")}
            className={`shrink-0 whitespace-nowrap border-b-2 px-4 py-2 text-sm font-medium ${
              activeTab === "subscribers"
                ? "border-neutral-900 text-neutral-900"
                : "border-transparent text-neutral-600 hover:text-neutral-900"
            }`}
          >
            Subscribers
          </button>
        </div>
      </div>

      {activeTab === "subscribers" ? (
        subLoading ? (
          <p className="text-sm text-neutral-500">Loading subscribers...</p>
        ) : subError ? (
          <p className="text-sm text-red-600">{subError}</p>
        ) : subscribers.length === 0 ? (
          <p className="text-sm text-neutral-500">No newsletter subscribers yet.</p>
        ) : (
          <>
            <div className="hidden overflow-x-auto rounded-lg border border-neutral-200 md:block">
              <table className="w-full text-left text-sm">
                <thead className="border-b border-neutral-200 bg-neutral-50">
                  <tr>
                    <th className="px-4 py-3 font-medium">Email</th>
                    <th className="px-4 py-3 font-medium">Status</th>
                    <th className="px-4 py-3 font-medium">Subscribed</th>
                  </tr>
                </thead>
                <tbody>
                  {subscribers.map((subscriber) => (
                    <tr key={subscriber.id} className="border-b border-neutral-100">
                      <td className="px-4 py-3 font-medium break-words">{subscriber.email}</td>
                      <td className="px-4 py-3">
                        <span className="inline-block rounded bg-green-100 px-2 py-1 text-xs font-medium text-green-700">
                          Active
                        </span>
                      </td>
                      <td className="px-4 py-3 text-neutral-600">
                        {new Date(subscriber.subscribed_at).toLocaleDateString()}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="grid gap-4 md:hidden">
              {subscribers.map((subscriber) => (
                <div
                  key={subscriber.id}
                  className="rounded-lg border border-neutral-200 bg-white p-4"
                >
                  <div className="flex items-start justify-between gap-3">
                    <p className="font-medium break-all text-neutral-900">{subscriber.email}</p>
                    <span className="shrink-0 rounded bg-green-100 px-2 py-1 text-xs font-medium text-green-700">
                      Active
                    </span>
                  </div>
                  <dl className="mt-3 flex justify-between gap-3 text-sm">
                    <dt className="text-neutral-500">Subscribed</dt>
                    <dd className="text-neutral-600">
                      {new Date(subscriber.subscribed_at).toLocaleDateString()}
                    </dd>
                  </dl>
                </div>
              ))}
            </div>

            {subMeta && subMeta.pages > 1 && (
              <div className="mt-4 flex items-center justify-between">
                <p className="text-sm text-neutral-600">
                  Page {subMeta.page} of {subMeta.pages} ({subMeta.total} total)
                </p>
                <div className="flex gap-2">
                  <button
                    type="button"
                    onClick={() => setSubPage((p) => Math.max(1, p - 1))}
                    disabled={subPage === 1}
                    className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                  >
                    Previous
                  </button>
                  <button
                    type="button"
                    onClick={() => setSubPage((p) => Math.min(subMeta.pages, p + 1))}
                    disabled={subPage === subMeta.pages}
                    className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                  >
                    Next
                  </button>
                </div>
              </div>
            )}
          </>
        )
      ) : loading ? (
        <p className="text-sm text-neutral-500">Loading customers...</p>
      ) : error ? (
        <p className="text-sm text-red-600">{error}</p>
      ) : customers.length === 0 ? (
        <p className="text-sm text-neutral-500">No customers found.</p>
      ) : (
        <>
          <div className="hidden overflow-x-auto rounded-lg border border-neutral-200 md:block">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-neutral-200 bg-neutral-50">
                <tr>
                  <th className="px-4 py-3 font-medium">Name</th>
                  <th className="px-4 py-3 font-medium">Email</th>
                  <th className="px-4 py-3 font-medium">Phone</th>
                  <th className="px-4 py-3 font-medium">Status</th>
                  <th className="px-4 py-3 font-medium">Joined</th>
                  <th className="px-4 py-3 font-medium">Actions</th>
                </tr>
              </thead>
              <tbody>
                {customers.map((customer) => (
                  <tr key={customer.id} className="border-b border-neutral-100">
                    <td className="px-4 py-3 font-medium">{customer.name}</td>
                    <td className="px-4 py-3 break-words">{customer.email}</td>
                    <td className="px-4 py-3">{customer.phone || "—"}</td>
                    <td className="px-4 py-3">
                      <span
                        className={`inline-block rounded px-2 py-1 text-xs font-medium ${
                          customer.email_verified === 1
                            ? "bg-green-100 text-green-700"
                            : "bg-amber-100 text-amber-700"
                        }`}
                      >
                        {customer.email_verified === 1 ? "Verified" : "Unverified"}
                      </span>
                    </td>
                    <td className="px-4 py-3 text-neutral-600">
                      {new Date(customer.created_at).toLocaleDateString()}
                    </td>
                    <td className="px-4 py-3">
                      <button
                        onClick={() => openView(customer)}
                        className="whitespace-nowrap text-sm text-neutral-600 hover:underline"
                      >
                        View
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="grid gap-4 md:hidden">
            {customers.map((customer) => (
              <div
                key={customer.id}
                className="rounded-lg border border-neutral-200 bg-white p-4"
              >
                <div className="flex items-start justify-between gap-3">
                  <p className="font-medium leading-tight">{customer.name}</p>
                  <span
                    className={`shrink-0 rounded px-2 py-1 text-xs font-medium ${
                      customer.email_verified === 1
                        ? "bg-green-100 text-green-700"
                        : "bg-amber-100 text-amber-700"
                    }`}
                  >
                    {customer.email_verified === 1 ? "Verified" : "Unverified"}
                  </span>
                </div>
                <dl className="mt-3 space-y-2 text-sm">
                  <div>
                    <dt className="text-xs font-medium uppercase tracking-wide text-neutral-500">
                      Email
                    </dt>
                    <dd className="mt-1 break-words break-all text-neutral-900">
                      {customer.email}
                    </dd>
                  </div>
                  <div className="flex justify-between gap-3">
                    <dt className="text-neutral-500">Phone</dt>
                    <dd className="font-medium">{customer.phone || "—"}</dd>
                  </div>
                  <div className="flex justify-between gap-3">
                    <dt className="text-neutral-500">Joined</dt>
                    <dd className="text-neutral-600">
                      {new Date(customer.created_at).toLocaleDateString()}
                    </dd>
                  </div>
                </dl>
                <button
                  onClick={() => openView(customer)}
                  className="mt-4 w-full rounded-md border border-neutral-300 px-3 py-1.5 text-sm font-medium text-neutral-700 hover:bg-neutral-50"
                >
                  View
                </button>
              </div>
            ))}
          </div>

          {meta && meta.pages > 1 && (
            <div className="mt-4 flex items-center justify-between">
              <p className="text-sm text-neutral-600">
                Page {meta.page} of {meta.pages} ({meta.total} total)
              </p>
              <div className="flex gap-2">
                <button
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                  disabled={page === 1}
                  className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                >
                  Previous
                </button>
                <button
                  onClick={() => setPage((p) => Math.min(meta.pages, p + 1))}
                  disabled={page === meta.pages}
                  className="rounded border border-neutral-300 px-3 py-1 text-sm disabled:opacity-50"
                >
                  Next
                </button>
              </div>
            </div>
          )}
        </>
      )}

      {isViewOpen && viewCustomer && (
        <div
          ref={customerContainerRef}
          className="fixed inset-0 z-50 flex items-center justify-center p-4"
        >
          <button
            type="button"
            aria-label="Close customer details"
            aria-hidden="true"
            tabIndex={-1}
            onClick={closeView}
            className="absolute inset-0 bg-black/40"
          />
          <div
            ref={customerDialogRef}
            role="dialog"
            aria-modal="true"
            aria-labelledby="customer-dialog-title"
            tabIndex={-1}
            className="relative max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-xl bg-white p-6 shadow-xl"
          >
            <div className="flex items-start justify-between gap-4">
              <div>
                <h2 id="customer-dialog-title" className="font-serif text-xl">{viewCustomer.name}</h2>
                <p className="mt-1 break-all text-sm text-neutral-500">{viewCustomer.email}</p>
              </div>
              <button
                type="button"
                aria-label="Close"
                onClick={closeView}
                className="rounded-md p-1 text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900"
              >
                <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
                  <path d="M6 6L18 18M18 6L6 18" strokeLinecap="round" />
                </svg>
              </button>
            </div>
            <dl className="mt-4 space-y-3 text-sm">
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Phone</dt>
                <dd className="font-medium">{viewCustomer.phone || "—"}</dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Status</dt>
                <dd>
                  <span className={`rounded px-2 py-1 text-xs font-medium ${viewCustomer.email_verified === 1 ? "bg-green-100 text-green-700" : "bg-amber-100 text-amber-700"}`}>
                    {viewCustomer.email_verified === 1 ? "Verified" : "Unverified"}
                  </span>
                </dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Joined</dt>
                <dd>{new Date(viewCustomer.created_at).toLocaleString()}</dd>
              </div>
              <div className="flex justify-between gap-4">
                <dt className="text-neutral-500">Email</dt>
                <dd className="break-all text-right">{viewCustomer.email}</dd>
              </div>
            </dl>
            {viewLoading ? (
              <p className="mt-4 text-sm text-neutral-500">Loading orders…</p>
            ) : viewCustomer.orders && viewCustomer.orders.length > 0 ? (
              <div className="mt-6">
                <h3 className="text-sm font-medium">Orders ({viewCustomer.orders_meta?.total ?? viewCustomer.orders.length})</h3>
                <ul className="mt-2 divide-y divide-neutral-100 rounded-lg border border-neutral-200">
                  {viewCustomer.orders.map((order) => (
                    <li key={order.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                      <span>#{order.id} · {order.status}</span>
                      <span className="font-medium">{order.total_amount} MAD</span>
                    </li>
                  ))}
                </ul>
              </div>
            ) : (
              !viewLoading && <p className="mt-4 text-sm text-neutral-500">No orders for this customer.</p>
            )}
            {viewError ? <p role="alert" className="mt-4 text-sm text-red-700">{viewError}</p> : null}
            {viewCustomer.orders_meta && viewCustomer.orders_meta.pages > 1 ? (
              <nav aria-label="Customer order pages" className="mt-4 flex items-center gap-3 text-sm">
                <button type="button" disabled={viewLoading || viewCustomer.orders_meta.page <= 1}
                  onClick={() => openView(viewCustomer, viewCustomer.orders_meta!.page - 1)}
                  className="rounded border border-neutral-300 px-3 py-2 disabled:opacity-40">Previous</button>
                <span aria-live="polite">Page {viewCustomer.orders_meta.page} of {viewCustomer.orders_meta.pages}</span>
                <button type="button" disabled={viewLoading || viewCustomer.orders_meta.page >= viewCustomer.orders_meta.pages}
                  onClick={() => openView(viewCustomer, viewCustomer.orders_meta!.page + 1)}
                  className="rounded border border-neutral-300 px-3 py-2 disabled:opacity-40">Next</button>
              </nav>
            ) : null}
          </div>
        </div>
      )}
    </div>
  );
}
