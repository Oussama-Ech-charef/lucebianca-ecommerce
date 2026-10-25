"use client";

import { useSyncExternalStore } from "react";
import type { CustomerAuthPayload } from "./types";

const SESSION_KEY = "lucebianca:customer:session:v1";
type Session = CustomerAuthPayload | null;
let cached: Session | undefined;
let epoch = 0;
const listeners = new Set<() => void>();

function read(): Session | undefined {
  if (typeof window === "undefined") return undefined;
  try {
    const value = JSON.parse(window.localStorage.getItem(SESSION_KEY) ?? "null") as Session;
    return value && typeof value.token === "string" && value.user
      && Number.isSafeInteger(value.user.id) && value.user.id > 0
      && typeof value.user.name === "string" && typeof value.user.email === "string" ? value : null;
  } catch { return undefined; }
}

function update(next: Session): void {
  if (cached?.user.id !== next?.user.id || (cached !== null && next === null)) epoch += 1;
  cached = next;
  for (const listener of listeners) listener();
}

function snapshot(): Session {
  if (cached === undefined) cached = read() ?? null;
  return cached;
}

function onStorage(event: StorageEvent): void {
  if (event.key === SESSION_KEY || event.key === null) {
    if (event.key === SESSION_KEY && event.newValue === null) { update(null); return; }
    const next = read();
    if (next !== undefined) update(next);
  }
}

function subscribe(listener: () => void): () => void {
  if (listeners.size === 0) window.addEventListener("storage", onStorage);
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
    if (listeners.size === 0) window.removeEventListener("storage", onStorage);
  };
}

export function getCustomerSession(): Session { return snapshot(); }

/** Read the latest shared credential before a request or cross-tab refresh. */
export function getLatestCustomerSession(): Session {
  const next = read();
  if (next === undefined) return snapshot();
  if (JSON.stringify(snapshot()) !== JSON.stringify(next)) update(next);
  return snapshot();
}

export function customerSessionEpoch(): number { return epoch; }

export function saveCustomerSession(payload: CustomerAuthPayload): void {
  const next = { token: payload.token, user: payload.user };
  try { window.localStorage.setItem(SESSION_KEY, JSON.stringify(next)); } catch { /* Keep the current tab usable. */ }
  update(next);
}

export function clearCustomerSession(): void {
  try { window.localStorage.removeItem(SESSION_KEY); } catch { /* Clear in-memory credentials too. */ }
  update(null);
}

export function useCustomerSession(): Session {
  return useSyncExternalStore(subscribe, snapshot, () => null);
}
