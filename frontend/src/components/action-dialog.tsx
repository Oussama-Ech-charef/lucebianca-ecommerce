"use client";

import { createContext, useCallback, useContext, useEffect, useRef, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { usePathname } from "next/navigation";
import { useModalDialog } from "@/lib/use-modal-dialog";

type DialogRequest = { message: string; kind: "confirm" | "notice" };
type DialogTone = "danger" | "warning" | "success" | "info";
type ActionDialogContext = {
  confirmAction: (message: string) => Promise<boolean>;
  showNotice: (message: string) => Promise<void>;
};
const Context = createContext<ActionDialogContext | null>(null);

function resolveDialogMeta(request: DialogRequest): {
  tone: DialogTone;
  title: string;
} {
  const lower = request.message.toLowerCase();
  if (request.kind === "confirm") {
    if (/\b(delete|remove|permanently|cannot be undone)\b/.test(lower)) {
      return { tone: "danger", title: "Confirm deletion" };
    }
    if (/\b(log out|logout|sign out)\b/.test(lower)) {
      return { tone: "warning", title: "Confirm sign out" };
    }
    if (/\bcancel\b/.test(lower)) {
      return { tone: "warning", title: "Confirm cancellation" };
    }
    return { tone: "info", title: "Confirm action" };
  }

  if (/\b(failed|error|could not|cannot|unable|expired|invalid|rejected|blocked)\b/.test(lower)) {
    return { tone: "danger", title: "Action failed" };
  }
  if (/\b(warning|unsaved|limit|attention)\b/.test(lower)) {
    return { tone: "warning", title: "Warning" };
  }
  if (/\b(success|saved|created|updated|deleted|sent|approved|confirmed|uploaded)\b/.test(lower)) {
    return { tone: "success", title: "Success" };
  }
  return { tone: "info", title: "Notice" };
}

const TONE_STYLES: Record<
  DialogTone,
  { border: string; badge: string; confirmBtn: string }
> = {
  danger: {
    border: "border-t-4 border-t-red-600",
    badge: "bg-red-50 text-red-600 ring-1 ring-red-200",
    confirmBtn: "bg-red-600 text-white hover:bg-red-700",
  },
  warning: {
    border: "border-t-4 border-t-amber-500",
    badge: "bg-amber-50 text-amber-600 ring-1 ring-amber-200",
    confirmBtn: "bg-neutral-900 text-white hover:bg-neutral-700",
  },
  success: {
    border: "border-t-4 border-t-emerald-600",
    badge: "bg-emerald-50 text-emerald-600 ring-1 ring-emerald-200",
    confirmBtn: "bg-emerald-600 text-white hover:bg-emerald-700",
  },
  info: {
    border: "border-t-4 border-t-neutral-900",
    badge: "bg-neutral-100 text-neutral-800 ring-1 ring-neutral-200",
    confirmBtn: "bg-neutral-900 text-white hover:bg-neutral-700",
  },
};

function ToneIcon({ tone }: { tone: DialogTone }) {
  if (tone === "danger") {
    return (
      <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.75} aria-hidden="true">
        <circle cx="12" cy="12" r="9" />
        <path d="M12 8v4M12 16h.01" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    );
  }
  if (tone === "warning") {
    return (
      <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.75} aria-hidden="true">
        <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z" strokeLinecap="round" strokeLinejoin="round" />
        <path d="M12 9v4M12 17h.01" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    );
  }
  if (tone === "success") {
    return (
      <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.75} aria-hidden="true">
        <circle cx="12" cy="12" r="9" />
        <path d="m9 12 2 2 4-4" strokeLinecap="round" strokeLinejoin="round" />
      </svg>
    );
  }
  return (
    <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.75} aria-hidden="true">
      <circle cx="12" cy="12" r="9" />
      <path d="M12 16v-4M12 8h.01" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

export function ActionDialogProvider({ children }: { children: ReactNode }) {
  const [request, setRequest] = useState<DialogRequest | null>(null);
  const pending = useRef<((answer: boolean) => void) | null>(null);
  const overlayRef = useRef<HTMLDivElement | null>(null);
  const dialogRef = useRef<HTMLDivElement | null>(null);
  const cancelRef = useRef<HTMLButtonElement | null>(null);
  const pathname = usePathname();
  const previousPath = useRef(pathname);

  const finish = useCallback((answer: boolean) => {
    const resolve = pending.current;
    pending.current = null;
    setRequest(null);
    resolve?.(answer);
  }, []);
  const open = useCallback((message: string, kind: DialogRequest["kind"]): Promise<boolean> => {
    // Do not replace an unresolved confirmation with another action.
    if (pending.current) return Promise.resolve(false);
    return new Promise((resolve) => { pending.current = resolve; setRequest({ message, kind }); });
  }, []);
  const confirmAction = useCallback((message: string) => open(message, "confirm"), [open]);
  const showNotice = useCallback(async (message: string) => { await open(message, "notice"); }, [open]);
  useEffect(() => {
    if (previousPath.current !== pathname) {
      previousPath.current = pathname;
      if (pending.current) finish(false);
    }
  }, [pathname, finish]);
  useEffect(() => () => { pending.current?.(false); pending.current = null; }, []);
  useModalDialog({ open: request !== null, onClose: () => finish(false), containerRef: overlayRef,
    dialogRef, initialFocusRef: cancelRef });

  const meta = request ? resolveDialogMeta(request) : null;
  const styles = meta ? TONE_STYLES[meta.tone] : null;

  return <Context.Provider value={{ confirmAction, showNotice }}>
    {children}
    {request && meta && styles && createPortal(
      <div ref={overlayRef} className="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4 backdrop-blur-[1px]">
        <button type="button" aria-hidden="true" tabIndex={-1} onClick={() => finish(false)}
          className="absolute inset-0 cursor-default" />
        <div ref={dialogRef} role="dialog" aria-modal="true" aria-labelledby="action-dialog-title"
          aria-describedby="action-dialog-message" tabIndex={-1}
          className={`relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-6 text-neutral-900 shadow-2xl sm:p-7 ${styles.border}`}>
          <div className="flex items-start gap-3.5">
            <div className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-full ${styles.badge}`}>
              <ToneIcon tone={meta.tone} />
            </div>
            <div className="min-w-0 flex-1">
              <h2 id="action-dialog-title" className="font-serif text-xl font-medium text-neutral-900">{meta.title}</h2>
              <p id="action-dialog-message" className="mt-2 whitespace-pre-wrap break-words text-sm leading-6 text-neutral-600">{request.message}</p>
            </div>
          </div>
          <div className="mt-6 flex flex-wrap justify-end gap-3">
            {request.kind === "confirm" && <button ref={cancelRef} type="button" onClick={() => finish(false)}
              className="min-h-10 rounded-lg border border-neutral-300 bg-white px-4 text-sm font-medium text-neutral-700 transition-colors hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2">Cancel</button>}
            <button ref={request.kind === "notice" ? cancelRef : undefined} type="button" onClick={() => finish(true)}
              className={`min-h-10 rounded-lg px-5 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 ${styles.confirmBtn}`}>{request.kind === "confirm" ? "Confirm" : "OK"}</button>
          </div>
        </div>
      </div>, document.body)}
  </Context.Provider>;
}

export function useActionDialog(): ActionDialogContext {
  const value = useContext(Context);
  if (!value) throw new Error("ActionDialogProvider is missing.");
  return value;
}
