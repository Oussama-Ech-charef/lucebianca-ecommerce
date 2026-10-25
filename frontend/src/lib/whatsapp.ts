/**
 * WhatsApp deep links for the storefront.
 *
 * The live number is stored
 * in `settings.whatsapp_number` (admin: Store Info → WhatsApp Number) and
 * exposed via GET /api/settings/public. International format: 212XXXXXXXXX.
 * Centralized fallback lives in `lib/config.ts` (`WHATSAPP_FALLBACK`) to keep
 * TODOs in one launch checklist; this re-export keeps existing imports working.
 * Runtime consumers should prefer `whatsapp_number` from public settings.
 */
import { WHATSAPP_FALLBACK } from "./config";

export const WHATSAPP_NUMBER = WHATSAPP_FALLBACK;

export function normalizeWhatsAppNumber(value?: string | null): string | null {
  if (!value || !/^[+0-9()\s-]+$/.test(value.trim())) return null;
  const digits = value.replace(/\D/g, "");
  return /^[1-9]\d{7,14}$/.test(digits) && digits !== "212612345678" ? digits : null;
}

export function buildWhatsAppLink(message: string, number?: string): string {
  const normalized = normalizeWhatsAppNumber(number ?? WHATSAPP_FALLBACK);
  if (!normalized) throw new Error("WhatsApp ordering is unavailable. Please choose another payment method.");
  return `https://wa.me/${normalized}?text=${encodeURIComponent(message)}`;
}

export const WHATSAPP_GENERIC_MESSAGE =
  "Hello Luce Bianca! I'm interested in your collection.";
