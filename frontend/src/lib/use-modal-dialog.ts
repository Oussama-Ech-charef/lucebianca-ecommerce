"use client";

import { useEffect, useRef, type RefObject } from "react";

/**
 * Shared modal/drawer lifecycle for the hand-built dialogs in this project.
 *
 * The hook is intentionally dependency-free (no dialog library) and owns the
 * behaviour that must match `role="dialog" aria-modal="true"`:
 *
 * - initial focus inside the panel, with a focusable fallback for empty panels;
 * - forward/reverse Tab containment, including focus that starts outside;
 * - Escape closing through the caller's `onClose`;
 * - background isolation (`inert` + `aria-hidden` on non-dialog branches);
 * - body scroll lock that restores the previous value;
 * - focus restoration to the element that opened the dialog;
 * - cleanup on close, unmount, responsive changes and absent/disabled targets.
 *
 * The caller supplies the overlay root (`containerRef`) and the dialog panel
 * (`dialogRef`). Siblings of the overlay root are made inert, so a backdrop
 * inside the overlay stays clickable but should be removed from the tab order
 * with `tabIndex={-1}` and `aria-hidden="true"`.
 */

const FOCUSABLE_SELECTOR = [
  "a[href]",
  "button:not([disabled])",
  "input:not([disabled])",
  "select:not([disabled])",
  "textarea:not([disabled])",
  "[tabindex]:not([tabindex='-1'])",
].join(",");

type ModalDialogOptions<T extends HTMLElement> = {
  open: boolean;
  onClose: () => void;
  /** Overlay root; siblings outside it are made inert while open. */
  containerRef: RefObject<HTMLElement | null>;
  /** Dialog panel that receives focus and owns the Tab loop. */
  dialogRef: RefObject<T | null>;
  /** Optional element to focus on open instead of the first focusable. */
  initialFocusRef?: RefObject<HTMLElement | null>;
};

function getFocusableElements(root: HTMLElement): HTMLElement[] {
  return Array.from(
    root.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR),
  ).filter((element) => {
    if (element.tabIndex < 0) return false;
    if (element.getAttribute("aria-hidden") === "true") return false;
    const style = window.getComputedStyle(element);
    if (style.visibility === "hidden" || style.display === "none") return false;
    return element.getClientRects().length > 0;
  });
}

export function useModalDialog<T extends HTMLElement = HTMLDivElement>({
  open,
  onClose,
  containerRef,
  dialogRef,
  initialFocusRef,
}: ModalDialogOptions<T>) {
  const onCloseRef = useRef(onClose);
  const initialFocusRefRef = useRef(initialFocusRef);

  // Keep the latest callbacks without retriggering the open effect on every
  // render (the components define their close handlers inline).
  useEffect(() => {
    onCloseRef.current = onClose;
    initialFocusRefRef.current = initialFocusRef;
  });

  useEffect(() => {
    if (!open) return;

    const container = containerRef.current;
    const dialog = dialogRef.current;
    if (!container || !dialog) return;
    const dialogElement: T = dialog;

    const previouslyFocused =
      document.activeElement instanceof HTMLElement
        ? document.activeElement
        : null;

    // Isolate every sibling branch outside the overlay, walking up to the
    // app root. This keeps background controls out of the tab order and the
    // accessibility tree while leaving the overlay's own backdrop interactive.
    const isolated: {
      element: HTMLElement;
      inert: boolean;
      ariaHidden: string | null;
    }[] = [];
    let branch: HTMLElement = container;
    while (branch !== document.body && branch.parentElement) {
      const parent = branch.parentElement;
      for (const sibling of Array.from(parent.children)) {
        if (sibling === branch || sibling.contains(branch)) continue;
        if (!(sibling instanceof HTMLElement)) continue;
        isolated.push({
          element: sibling,
          inert: sibling.inert,
          ariaHidden: sibling.getAttribute("aria-hidden"),
        });
        sibling.inert = true;
        sibling.setAttribute("aria-hidden", "true");
      }
      branch = parent;
    }

    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    dialogElement.setAttribute("data-modal-open", "true");

    function focusInitial() {
      const preferred = initialFocusRefRef.current?.current;
      if (preferred && dialogElement.contains(preferred)) {
        preferred.focus({ preventScroll: true });
        return;
      }
      const focusable = getFocusableElements(dialogElement);
      if (focusable.length > 0) {
        focusable[0].focus({ preventScroll: true });
        return;
      }
      if (dialogElement.tabIndex < 0) dialogElement.tabIndex = -1;
      dialogElement.focus({ preventScroll: true });
    }

    const focusFrame = window.requestAnimationFrame(focusInitial);

    function isTopModal() {
      const openDialogs = document.querySelectorAll("[data-modal-open='true']");
      return openDialogs[openDialogs.length - 1] === dialogElement;
    }

    function onKeyDown(event: KeyboardEvent) {
      if (!isTopModal()) return;
      if (event.key === "Escape") {
        event.preventDefault();
        event.stopPropagation();
        onCloseRef.current();
        return;
      }
      if (event.key !== "Tab") return;

      const focusable = getFocusableElements(dialogElement);
      if (focusable.length === 0) {
        event.preventDefault();
        if (dialogElement.tabIndex < 0) dialogElement.tabIndex = -1;
        dialogElement.focus({ preventScroll: true });
        return;
      }

      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      const active = document.activeElement;

      if (event.shiftKey) {
        if (active === first || !dialogElement.contains(active)) {
          event.preventDefault();
          last.focus({ preventScroll: true });
        }
      } else if (active === last || !dialogElement.contains(active)) {
        event.preventDefault();
        first.focus({ preventScroll: true });
      }
    }

    function onFocusIn(event: FocusEvent) {
      if (!isTopModal()) return;
      const target = event.target;
      if (!(target instanceof Element)) return;
      if (dialogElement.contains(target)) return;
      const focusable = getFocusableElements(dialogElement);
      if (focusable.length > 0) {
        focusable[0].focus({ preventScroll: true });
      } else {
        if (dialogElement.tabIndex < 0) dialogElement.tabIndex = -1;
        dialogElement.focus({ preventScroll: true });
      }
    }

    document.addEventListener("keydown", onKeyDown, true);
    document.addEventListener("focusin", onFocusIn, true);

    return () => {
      window.cancelAnimationFrame(focusFrame);
      document.removeEventListener("keydown", onKeyDown, true);
      document.removeEventListener("focusin", onFocusIn, true);
      dialogElement.removeAttribute("data-modal-open");

      for (const item of isolated) {
        item.element.inert = item.inert;
        if (item.ariaHidden === null) {
          item.element.removeAttribute("aria-hidden");
        } else {
          item.element.setAttribute("aria-hidden", item.ariaHidden);
        }
      }

      document.body.style.overflow = previousOverflow;

      // Restore focus into the underlying modal when closing a stacked dialog.
      const remainingDialogs = document.querySelectorAll("[data-modal-open='true']");
      const topRemaining = remainingDialogs[remainingDialogs.length - 1];
      if (
        previouslyFocused &&
        previouslyFocused.isConnected &&
        (!topRemaining || topRemaining.contains(previouslyFocused))
      ) {
        previouslyFocused.focus({ preventScroll: true });
      }
    };
  }, [open, containerRef, dialogRef]);
}
