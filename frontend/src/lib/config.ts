/**
 * Centralized frontend configuration — single source for all
 * production-sensitive placeholders (phase: production readiness audit).
 *
 * DO NOT invent real business values here. Every entry that is a placeholder
 * is marked `TODO (launch)` and must be replaced by the owner before the
 * production build. Required production URLs stop the build/startup boundary;
 * optional business content remains a launch warning until the owner supplies
 * its real values.
 *
 * Sources:
 * - `NEXT_PUBLIC_SITE_URL` → site.ts / sitemap / robots / OG
 * - `NEXT_PUBLIC_API_URL`  → api.ts / admin.ts / storefront
 * - WhatsApp, social, shipping, sizes, legal/about copy → respective pages
 */

// ---------------------------------------------------------------------------
// Site & API — local vs production URLs
// ---------------------------------------------------------------------------

/**
 * TODO (launch): set `NEXT_PUBLIC_SITE_URL` to the real domain
 * (e.g. https://lucebianca.co) in `frontend/.env.production` or on Vercel.
 * Local dev fallback is `http://localhost:3000`.
 * Validation: must be https in production, no trailing slash, no localhost.
 */
export const SITE_URL = process.env.NEXT_PUBLIC_SITE_URL ?? "http://localhost:3000";

/**
 * TODO (launch): set `NEXT_PUBLIC_API_URL` to the VPS PHP API origin
 * Local dev fallback is `http://localhost:8090`, matching the storefront host
 * so SameSite refresh cookies are sent on browser requests.
 */
export const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8090";

/**
 * Returns true when running against the real production domain (used to
 * make missing-config failures visible without inventing values).
 */
export function isProductionSite(url: string = SITE_URL): boolean {
  try {
    const u = new URL(url);
    const host = u.hostname.toLowerCase();
    return u.protocol === "https:"
      && u.username === "" && u.password === ""
      && host !== "localhost" && !host.endsWith(".localhost")
      && !host.startsWith("127.") && host !== "0.0.0.0" && host !== "[::1]";
  } catch {
    return false;
  }
}

/**
 * Production gate for required public URLs, plus warnings for optional launch
 * content. Call from the root layout so invalid canonical/API URLs fail before
 * a production build or server can serve them.
 */
let productionConfigWarned = false;

export function warnIfPlaceholderConfig(): void {
  if (typeof window !== "undefined" || process.env.NODE_ENV !== "production") return;
  if (productionConfigWarned) return;
  const requiredIssues: string[] = [];
  if (!isProductionSite(SITE_URL)) requiredIssues.push("NEXT_PUBLIC_SITE_URL must be a valid non-local HTTPS URL.");
  if (!isProductionSite(API_URL)) requiredIssues.push("NEXT_PUBLIC_API_URL must be a valid non-local HTTPS URL.");
  if (requiredIssues.length) {
    throw new Error("[Luce Bianca] Production configuration is invalid:\n" + requiredIssues.map((m) => " - " + m).join("\n"));
  }
  productionConfigWarned = true;
  const optionalIssues: string[] = [];
  if (SOCIAL_LINKS.instagram === "#" || SOCIAL_LINKS.facebook === "#" || SOCIAL_LINKS.x === "#")
    optionalIssues.push("SOCIAL_LINKS still # — replace with real Luce Bianca URLs");
  if (optionalIssues.length) {
    console.warn("[Luce Bianca] Optional launch config placeholders active:\n" + optionalIssues.map((m) => " - " + m).join("\n"));
  }
}

// ---------------------------------------------------------------------------
// WhatsApp — single fallback number (live value is `settings.whatsapp_number`)
// ---------------------------------------------------------------------------
/**
 * TODO (launch): replace fallback via admin `settings.whatsapp_number`
 * (exposed as `whatsapp_number` in `GET /api/settings/public`). This
 * constant is only the compile-time fallback before settings load.
 */
export const WHATSAPP_FALLBACK = process.env.NEXT_PUBLIC_WHATSAPP_NUMBER ?? "";

// ---------------------------------------------------------------------------
// Social links — footer (phase: placeholder)
// ---------------------------------------------------------------------------
/**
 * TODO (launch): replace `#` placeholders with real Luce Bianca business URLs
 * (e.g. https://instagram.com/lucebianca.ma). Centralized here so the launch
 * checklist has one place to verify.
 */
export const SOCIAL_LINKS = {
  instagram: "#",
  facebook: "#",
  x: "#",
} as const;

// ---------------------------------------------------------------------------
// Legacy shipping placeholders (not used by the public shipping page)
// ---------------------------------------------------------------------------
/**
 * Kept as historical placeholders only. The shipping page reads the current
 * public settings and does not present these values as live policy. Supported
 * regions and delivery times still require owner confirmation.
 */
export const SHIPPING_FALLBACK = [
  { region: "Casablanca", cost: "25 MAD", time: "1–2 business days" },
  { region: "Other Moroccan cities", cost: "45 MAD", time: "2–4 business days" },
  { region: "International", cost: "200 MAD", time: "7–14 business days" },
] as const;

export const FREE_SHIPPING_THRESHOLD_FALLBACK = "500 MAD";

// ---------------------------------------------------------------------------
// Size guide — placeholder measurements (owner must measure real samples)
// ---------------------------------------------------------------------------
/**
 * TODO (launch): replace with real garment measurements (flat chest/length/
 * shoulder/sleeve in cm). File: `frontend/src/app/size-guide/page.tsx`.
 * Keep the oversized-fit note; do not change branding/typography.
 */
export const SIZE_CHART_FALLBACK = [
  { size: "XS", chest: "94", length: "68", shoulder: "44", sleeve: "20" },
  { size: "S", chest: "102", length: "71", shoulder: "47", sleeve: "21" },
  { size: "M", chest: "110", length: "74", shoulder: "50", sleeve: "22" },
  { size: "L", chest: "118", length: "77", shoulder: "53", sleeve: "23" },
  { size: "XL", chest: "126", length: "80", shoulder: "56", sleeve: "24" },
  { size: "XXL", chest: "134", length: "83", shoulder: "59", sleeve: "25" },
] as const;

// ---------------------------------------------------------------------------
// Image / SEO fallbacks
// ---------------------------------------------------------------------------
/**
 * Fallback social-share image (public/logo.png). Used when a product has no
 * own image. `site.ts` already re-exports this as `OG_IMAGE`.
 */
export const OG_IMAGE_FALLBACK = {
  url: `${SITE_URL}/logo.png`,
  width: 1536,
  height: 1024,
  alt: "Luce Bianca",
} as const;

/**
 * TODO (launch): set real SEO defaults in `settings` (`seo_title` etc.) or
 * at least verify `frontend/src/app/layout.tsx` `metadata.title/description`
 * and `site.ts` `SITE_URL` before launch. The current defaults are generic
 * and intentionally not branded beyond “Casual Luxury Tees”.
 */

// ---------------------------------------------------------------------------
// Legal / about copy — placeholders for owner/legal review
// ---------------------------------------------------------------------------
/**
 * TODO (launch): have the exact copy in `about/page.tsx`, `returns/page.tsx`,
 * `terms/page.tsx`, `privacy/page.tsx`, `shipping/page.tsx`, `size-guide/page.tsx`
 * reviewed by the owner and a Moroccan legal professional before launch.
 * These pages currently contain draft/placeholder text that preserves the visual
 * design but is not final business information.
 */

// ---------------------------------------------------------------------------
// Admin cookie — security attributes (cannot be HttpOnly from JS)
// ---------------------------------------------------------------------------
/**
 * Admin gate cookie `lb_admin_session` is set via `document.cookie` in
 * `frontend/src/lib/admin.ts`. `HttpOnly` cannot be set from JavaScript
 * (requires `Set-Cookie` header from the PHP API). `Secure` is added only
 * when `location.protocol === "https:"` to keep localhost `http` working.
 * This cookie contains only a non-secret navigation marker. It is not an
 * authentication credential; API authorization is enforced separately.
 */
export const ADMIN_COOKIE_NAME = "lb_admin_session";
