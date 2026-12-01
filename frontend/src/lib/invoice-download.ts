"use client";

import { API_URL } from "@/lib/config";
import { customerRequest } from "@/lib/customer-request";
import { customerSessionEpoch, getLatestCustomerSession } from "@/lib/customer-session";

/** Fetch private PDF bytes without confusing a privacy-preserving 404 with 401. */
export async function fetchInvoiceBlob(orderId: number, lookupToken?: string): Promise<Blob> {
  let token: string | undefined;
  let assertIdentity = () => {};
  if (!lookupToken) {
    const session = getLatestCustomerSession();
    if (!session) throw new Error("Please sign in again to download your invoice.");
    const generation = customerSessionEpoch();
    assertIdentity = () => {
      if (getLatestCustomerSession()?.user.id !== session.user.id || customerSessionEpoch() !== generation) {
        throw new Error("Your account session changed. Please reload this page.");
      }
    };
    // Invoice authorization deliberately returns 404 for an invalid bearer.
    // Use the existing coordinated renewal path on a customer-only endpoint
    // first, then request the PDF with the latest token for the same identity.
    await customerRequest("/api/account");
    assertIdentity();
    token = getLatestCustomerSession()?.token;
    if (!token) throw new Error("Please sign in again to download your invoice.");
  }

  const params = lookupToken ? `?token=${encodeURIComponent(lookupToken)}` : "";
  const controller = new AbortController();
  let timedOut = false;
  const timer = setTimeout(() => { timedOut = true; controller.abort(); }, 30_000);
  try {
    const response = await fetch(`${API_URL}/api/orders/${orderId}/invoice.pdf${params}`, {
      credentials: "include",
      headers: token ? { Authorization: `Bearer ${token}` } : {},
      signal: controller.signal,
    });
    if (!response.ok) throw new Error(response.status === 404 ? "Invoice not found." : "Could not prepare your invoice.");
    const blob = await response.blob();
    assertIdentity();
    return blob;
  } catch (error) {
    if (timedOut) throw new Error("The invoice request timed out. Please try again.");
    throw error;
  } finally {
    clearTimeout(timer);
  }
}
