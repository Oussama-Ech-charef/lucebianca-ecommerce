"use client";

import { useState } from "react";
import { API_URL } from "@/lib/config";
import { getCustomerSession } from "@/lib/customer-auth";

type Props = { orderId: number; lookupToken?: string };

/** Downloads a private invoice without putting a customer access JWT in a URL. */
export default function InvoiceDownloadButton({ orderId, lookupToken }: Props) {
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function download() {
    if (loading) return;
    setLoading(true); setError(null);
    try {
      const params = lookupToken ? `?token=${encodeURIComponent(lookupToken)}` : "";
      const session = getCustomerSession();
      const response = await fetch(`${API_URL}/api/orders/${orderId}/invoice.pdf${params}`, {
        credentials: "include", headers: session?.token ? { Authorization: `Bearer ${session.token}` } : {},
      });
      if (!response.ok) throw new Error(response.status === 404 ? "Invoice not found." : "Could not prepare your invoice.");
      const url = URL.createObjectURL(await response.blob());
      const anchor = document.createElement("a");
      anchor.href = url; anchor.download = `luce-bianca-order-${orderId}.pdf`;
      document.body.appendChild(anchor); anchor.click(); anchor.remove(); URL.revokeObjectURL(url);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "Could not prepare your invoice.");
    } finally { setLoading(false); }
  }
  return <div className="mt-6">
    <button type="button" onClick={download} disabled={loading}
      className="rounded-lg border border-neutral-900 px-5 py-3 text-sm font-medium text-neutral-900 transition-colors hover:bg-neutral-900 hover:text-white disabled:cursor-not-allowed disabled:opacity-50">
      {loading ? "Preparing invoice..." : "Download delivery invoice (PDF)"}
    </button>
    {error ? <p role="alert" className="mt-2 text-sm text-red-700">{error}</p> : null}
  </div>;
}
