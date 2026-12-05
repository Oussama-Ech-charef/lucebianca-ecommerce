"use client";

import { useEffect, useRef, useState } from "react";
import { useActionDialog } from "@/components/action-dialog";
import { useToast } from "@/components/toast";
import { adminRequest, getAdminSession } from "@/lib/admin";
import { runBulkDelete, type BulkItem } from "@/lib/bulk-delete";

type Options = { items: BulkItem[]; label: string; path: string; scope?: string; warning?: string; onFinished: (removedIds: number[]) => void };

export function useBulkDelete({ items, label, path, scope = "all", warning, onFinished }: Options) {
  const { confirmAction } = useActionDialog();
  const toast = useToast();
  const [selection, setSelection] = useState<{ scope: string; ids: number[] }>({ scope, ids: [] });
  const [busy, setBusy] = useState(false);
  const [summary, setSummary] = useState<string | null>(null);
  const active = useRef(true);
  const processing = useRef(false);
  const latest = useRef({ items, scope });
  const previousScope = useRef(scope);
  useEffect(() => { latest.current = { items, scope }; }, [items, scope]);
  useEffect(() => { active.current = true; return () => { active.current = false; }; }, []);
  useEffect(() => {
    if (previousScope.current !== scope) {
      previousScope.current = scope;
      // Selection must never reappear after switching pages or filters.
      setSelection({ scope, ids: [] });
      setSummary(null);
    }
  }, [scope]);

  const ids = selection.scope === scope ? selection.ids : [];
  const selected = items.filter((item) => ids.includes(item.id));
  const allSelected = items.length > 0 && selected.length === items.length;
  function toggle(id: number) {
    setSelection((current) => {
      const existing = current.scope === scope ? current.ids : [];
      return { scope, ids: existing.includes(id) ? existing.filter((value) => value !== id) : [...existing, id] };
    });
  }
  function toggleAll() { setSelection({ scope, ids: allSelected ? [] : items.map((item) => item.id) }); }
  async function removeSelected() {
    if (processing.current || selected.length === 0) return;
    const session = getAdminSession();
    if (!session) {
      const msg = "Please sign in again before deleting.";
      setSummary(msg);
      toast.error(msg);
      return;
    }
    const chosen = selected.map((item) => ({ ...item }));
    const names = chosen.map((item) => `• ${item.label}`).join("\n");
    if (!(await confirmAction(`Delete ${chosen.length} selected ${label}? This cannot be undone.${warning ? `\n${warning}` : ""}\n\n${names}`))) return;
    if (!active.current || processing.current) return;
    if (getAdminSession()?.token !== session.token || latest.current.scope !== scope || chosen.some((item) => !latest.current.items.some((current) => current.id === item.id && current.label === item.label))) {
      const msg = "The session or list changed. Review your selection and try again.";
      setSummary(msg);
      toast.error(msg);
      return;
    }
    processing.current = true;
    setBusy(true);
    setSummary(null);
    try {
      const result = await runBulkDelete(chosen,
        (id, signal) => adminRequest(`${path}/${id}`, session, { method: "DELETE", signal,
          beforeSend: () => active.current && latest.current.scope === scope && getAdminSession()?.token === session.token }),
        () => active.current && latest.current.scope === scope && getAdminSession()?.token === session.token);
      if (!active.current || latest.current.scope !== scope) return;
      const removed = [...result.deleted, ...result.missing].map((item) => item.id);
      setSelection({ scope, ids: [] });
      const summaryText = [
        `${result.deleted.length} deleted.`,
        result.missing.length ? `${result.missing.length} already missing.` : "",
        result.blocked.length ? `Could not delete: ${result.blocked.map((item) => item.label).join(", ")}. These items are in use or protected.` : "",
        result.pending.length ? `Not confirmed: ${result.pending.map((item) => item.label).join(", ")}. ${result.reason ?? ""}` : "",
      ].filter(Boolean).join(" ");
      setSummary(summaryText);
      if (result.blocked.length > 0 || result.pending.length > 0) {
        toast.error(summaryText);
      } else {
        toast.success(summaryText);
      }
      onFinished(removed);
    } finally {
      processing.current = false;
      if (active.current) setBusy(false);
    }
  }
  return { items, label, ids, selected, allSelected, busy, summary, toggle, toggleAll, removeSelected };
}

export type BulkSelection = ReturnType<typeof useBulkDelete>;

export function BulkCheckbox({ bulk, id, label }: { bulk: BulkSelection; id: number; label: string }) {
  return <input type="checkbox" aria-label={`Select ${label}`} checked={bulk.ids.includes(id)} disabled={bulk.busy}
    onChange={() => bulk.toggle(id)} className="h-4 w-4 shrink-0 accent-neutral-900 focus-visible:outline-2 focus-visible:outline-offset-2" />;
}

export function BulkSelectAll({ bulk, className = "" }: { bulk: BulkSelection; className?: string }) {
  const checkboxRef = useRef<HTMLInputElement | null>(null);
  useEffect(() => {
    if (checkboxRef.current) checkboxRef.current.indeterminate = bulk.selected.length > 0 && !bulk.allSelected;
  }, [bulk.selected.length, bulk.allSelected]);
  return <label className={`inline-flex min-h-10 items-center gap-2 text-sm font-medium ${className}`}>
    <input ref={checkboxRef} type="checkbox" aria-label={`Select all shown ${bulk.label}`} checked={bulk.allSelected}
      disabled={bulk.busy || bulk.items.length === 0} onChange={bulk.toggleAll}
      className="h-4 w-4 accent-neutral-900 focus-visible:outline-2 focus-visible:outline-offset-2" />
    <span className="sr-only">Select all shown {bulk.label}</span>
  </label>;
}

export function BulkToolbar({ bulk, mobileClass = "md:hidden" }: { bulk: BulkSelection; mobileClass?: string }) {
  if (bulk.items.length === 0) return null;
  const hasSelection = bulk.selected.length > 0;
  return <div className="my-3 flex flex-wrap items-center gap-3">
    <span className={`${mobileClass} inline-flex items-center gap-2 text-sm text-neutral-700`}><BulkSelectAll bulk={bulk} />Select all shown</span>
    <button type="button" disabled={bulk.busy || !hasSelection} onClick={() => void bulk.removeSelected()}
      className={`min-h-9 rounded-lg px-3.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 ${
        hasSelection
          ? "bg-red-600 text-white hover:bg-red-700"
          : "cursor-not-allowed border border-neutral-200 bg-white text-neutral-400"
      }`}>
      {bulk.busy ? "Deleting…" : `Delete selected (${bulk.selected.length})`}
    </button>
  </div>;
}
