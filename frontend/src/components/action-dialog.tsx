"use client";

import { createContext, useCallback, useContext, useEffect, useRef, useState, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { usePathname } from "next/navigation";
import { useModalDialog } from "@/lib/use-modal-dialog";

type DialogRequest = { message: string; kind: "confirm" | "notice" };
type ActionDialogContext = {
  confirmAction: (message: string) => Promise<boolean>;
  showNotice: (message: string) => Promise<void>;
};
const Context = createContext<ActionDialogContext | null>(null);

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

  return <Context.Provider value={{ confirmAction, showNotice }}>
    {children}
    {request && createPortal(
      <div ref={overlayRef} className="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4">
        <button type="button" aria-hidden="true" tabIndex={-1} onClick={() => finish(false)}
          className="absolute inset-0 cursor-default" />
        <div ref={dialogRef} role="dialog" aria-modal="true" aria-labelledby="action-dialog-title"
          aria-describedby="action-dialog-message" tabIndex={-1}
          className="relative max-h-[90vh] w-full max-w-md overflow-y-auto rounded-xl bg-white p-6 text-neutral-900 shadow-xl sm:p-8">
          <h2 id="action-dialog-title" className="font-serif text-2xl">{request.kind === "confirm" ? "Confirm action" : "Notice"}</h2>
          <p id="action-dialog-message" className="mt-3 whitespace-pre-wrap break-words text-sm leading-6 text-neutral-700">{request.message}</p>
          <div className="mt-7 flex flex-wrap justify-end gap-3">
            {request.kind === "confirm" && <button ref={cancelRef} type="button" onClick={() => finish(false)}
              className="min-h-11 rounded-lg border border-neutral-300 px-5 text-sm font-medium hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2">Cancel</button>}
            <button ref={request.kind === "notice" ? cancelRef : undefined} type="button" onClick={() => finish(true)}
              className="min-h-11 rounded-lg bg-neutral-900 px-5 text-sm font-medium text-white hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2">{request.kind === "confirm" ? "Confirm" : "OK"}</button>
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
