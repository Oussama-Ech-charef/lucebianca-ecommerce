"use client";

import { useState } from "react";
import { fetchInvoiceBlob } from "@/lib/invoice-download";

type Props = { orderId: number; lookupToken?: string };

/** Downloads a private invoice without putting a customer access JWT in a URL. */
export default function InvoiceDownloadButton({ orderId, lookupToken }: Props) {
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  async function download() {
    if (loading) return;
    setLoading(true); setError(null);
    try {
      const url = URL.createObjectURL(await fetchInvoiceBlob(orderId, lookupToken));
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
