"use client";

import { useState } from "react";
import { useRouter } from "next/navigation";
import ProductThumbnail from "@/components/product-thumbnail";
import { useToast } from "@/components/toast";
import { adminRequest, clearAdminSession, getAdminSession } from "@/lib/admin";
import type { ProductImage } from "@/lib/types";

type MediaImage = { public_id: string; image_url: string };

export default function MediaLibrary({ productId, onAttached }: {
  productId: number; onAttached: (images: ProductImage[]) => void;
}) {
  const toast = useToast();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [images, setImages] = useState<MediaImage[]>([]);
  const [selected, setSelected] = useState<string[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  async function load(next?: string) {
    const session = getAdminSession();
    if (!session) { clearAdminSession(); router.replace("/admin/login"); return; }
    setBusy(true); setError(null);
    try {
      const path = `/api/admin/media${next ? `?cursor=${encodeURIComponent(next)}` : ""}`;
      const response = await adminRequest(path, session);
      if (getAdminSession()?.token !== session.token) return;
      if (response.status === 401) { clearAdminSession(); router.replace("/admin/login"); return; }
      if (!response.ok) throw new Error("Could not load the image library. Please try again.");
      const result = await response.json();
      if (!Array.isArray(result?.data?.images)) throw new Error("The image library returned an invalid response.");
      setImages((previous) => next ? [...previous, ...result.data.images] : result.data.images);
      setCursor(typeof result.data.next_cursor === "string" ? result.data.next_cursor : null);
    } catch (err) { setError(err instanceof Error ? err.message : "Could not load the image library."); }
    finally { setBusy(false); }
  }

  async function attach() {
    const session = getAdminSession();
    if (!session) { clearAdminSession(); router.replace("/admin/login"); return; }
    setBusy(true); setError(null); setMessage(null);
    try {
      const response = await adminRequest(`/api/admin/products/${productId}/library-images`, session, {
        method: "POST", body: { public_ids: selected },
      });
      if (getAdminSession()?.token !== session.token) return;
      if (response.status === 401) { clearAdminSession(); router.replace("/admin/login"); return; }
      const result = await response.json().catch(() => null);
      if (!response.ok || !Array.isArray(result?.data?.images)) {
        throw new Error(result?.error || "Could not attach the images. Please try again.");
      }
      onAttached(result.data.images);
      setSelected([]);
      setMessage("Images added to this product.");
      toast.success("Images added to this product.");
    } catch (err) {
      const msg = err instanceof Error ? err.message : "Could not attach the images.";
      setError(msg);
      toast.error(msg);
    }
    finally { setBusy(false); }
  }

  return (
    <section className="space-y-3 border-t border-neutral-200 pt-4" aria-labelledby="media-library-heading">
      <h3 id="media-library-heading" className="text-sm font-medium">Cloudinary library</h3>
      <p className="text-sm text-neutral-600">Reuse images already uploaded to your Cloudinary account.</p>
      {!open ? <button type="button" onClick={() => { setOpen(true); void load(); }}
        className="min-h-10 rounded-lg border border-neutral-300 px-4 text-sm hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2">Choose from library</button> : (
        <>
          {busy && images.length === 0 && <p className="text-sm text-neutral-600">Loading images…</p>}
          {!busy && images.length === 0 && !error && <p className="text-sm text-neutral-600">No supported images were found in the library.</p>}
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
            {images.map((image) => <label key={image.public_id} className="cursor-pointer overflow-hidden rounded-lg border border-neutral-200 bg-white">
              <ProductThumbnail src={image.image_url} alt="" fallbackText="Image unavailable" width={320} height={160}
                imageClassName="h-32 w-full object-cover" fallbackClassName="flex h-32 items-center justify-center bg-neutral-100 text-sm" />
              <span className="flex items-center gap-2 p-2 text-sm"><input type="checkbox" checked={selected.includes(image.public_id)}
                disabled={busy || (!selected.includes(image.public_id) && selected.length >= 20)}
                onChange={(event) => setSelected((previous) => event.target.checked ? [...previous, image.public_id] : previous.filter((id) => id !== image.public_id))} />
                <span className="break-all">{image.public_id}</span></span>
            </label>)}
          </div>
          {cursor && <button type="button" disabled={busy} onClick={() => void load(cursor)} className="min-h-10 text-sm underline underline-offset-4 disabled:opacity-50">Load more images</button>}
          <div className="flex flex-wrap gap-3">
            <button type="button" disabled={busy || selected.length === 0} onClick={() => void attach()}
              className="min-h-10 rounded-lg bg-neutral-900 px-4 text-sm text-white hover:bg-neutral-700 disabled:opacity-50">{busy ? "Please wait…" : `Add selected (${selected.length})`}</button>
            <button type="button" disabled={busy} onClick={() => { setOpen(false); setSelected([]); setError(null); }} className="min-h-10 px-2 text-sm underline underline-offset-4">Close library</button>
          </div>
        </>
      )}
      {error && <p role="alert" className="text-sm text-red-700">{error} <button type="button" disabled={busy} onClick={() => void load()} className="underline">Retry</button></p>}
      {message && <p role="status" className="text-sm text-green-700">{message}</p>}
    </section>
  );
}
