import Image from "next/image";
import Link from "next/link";

import NewsletterForm from "@/components/newsletter-form";
import { isProductionSite, SOCIAL_LINKS } from "@/lib/config";

// Footer link groups. Help & Info pages are phase 14 (static/semi-static
// info + legal pages); the storefront is deliberately limited to real routes.
const SHOP_LINKS = [
  { label: "Shop All", href: "/shop" },
  { label: "Wishlist", href: "/wishlist" },
  { label: "Cart", href: "/cart" },
  { label: "My Account", href: "/account" },
];

const INFO_LINKS = [
  { label: "About", href: "/about" },
  { label: "Contact", href: "/contact" },
  { label: "Size guide", href: "/size-guide" },
  { label: "Shipping", href: "/shipping" },
  { label: "Returns", href: "/returns" },
];

const LEGAL_LINKS = [
  { label: "Terms", href: "/terms" },
  { label: "Privacy", href: "/privacy" },
];

function InstagramIcon() {
  return (
    <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <rect x={3} y={3} width={18} height={18} rx={5} />
      <circle cx={12} cy={12} r={4} />
      <circle cx={17.5} cy={6.5} r={1} fill="currentColor" stroke="none" />
    </svg>
  );
}

function FacebookIcon() {
  return (
    <svg className="h-4 w-4" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
      <path d="M14 8h3V4h-3c-2.5 0-4 1.5-4 4v3H7v4h3v5h4v-5h3l1-4h-4V8c0-.5.5-1 1-1Z" />
    </svg>
  );
}

function XIcon() {
  return (
    <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} aria-hidden="true">
      <path d="M4 4L20 20M20 4L4 20" strokeLinecap="round" />
    </svg>
  );
}

export default function Footer() {
  const socialLinks = [
    { label: "Instagram", href: SOCIAL_LINKS.instagram, Icon: InstagramIcon },
    { label: "Facebook", href: SOCIAL_LINKS.facebook, Icon: FacebookIcon },
    { label: "X (formerly Twitter)", href: SOCIAL_LINKS.x, Icon: XIcon },
  ].filter(({ href }) => isProductionSite(href));
  return (
    <footer className="border-t border-neutral-200 bg-white">
      <div className="mx-auto w-full max-w-6xl px-4 py-14 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 gap-10 md:grid-cols-2 lg:grid-cols-12 lg:gap-8">
          {/* Brand column */}
          <div className="flex flex-col items-center text-center md:items-start md:text-left lg:col-span-4">
            <Link href="/" className="flex items-center gap-2.5">
              <Image
                src="/logo.png"
                alt=""
                width={126}
                height={84}
                sizes="(max-width: 768px) 48px, 60px"
                className="h-10 w-auto md:h-11"
              />
              <span className="font-serif text-lg font-medium tracking-tight text-neutral-900">
                Luce Bianca
              </span>
            </Link>
            <p className="mt-2 text-[11px] uppercase tracking-[0.28em] text-neutral-400">
              Casual Luxury · Casablanca
            </p>
            <p className="mt-3 max-w-xs text-sm leading-relaxed text-neutral-500">
              Classic fits, original artwork, and fabrics crafted to be worn in every day.
            </p>
            {socialLinks.length > 0 && (
              <div className="mt-5 flex items-center gap-3">
                {socialLinks.map(({ label, href, Icon }) => (
                  <a
                    key={label}
                    href={href}
                    target="_blank"
                    rel="noopener noreferrer"
                    aria-label={label}
                    className="flex h-9 w-9 items-center justify-center rounded-full border border-neutral-200 text-neutral-600 transition-colors hover:border-neutral-900 hover:text-neutral-900"
                  >
                    <Icon />
                  </a>
                ))}
              </div>
            )}
          </div>

          {/* Navigation columns */}
          <nav
            aria-label="Footer"
            className="grid grid-cols-2 gap-8 text-center text-sm md:text-left lg:col-span-4"
          >
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-neutral-400">
                Shop
              </p>
              <ul className="mt-4 space-y-2.5">
                {SHOP_LINKS.map((link) => (
                  <li key={link.href}>
                    <Link
                      href={link.href}
                      className="text-neutral-600 transition-colors hover:text-neutral-900"
                    >
                      {link.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
            <div>
              <p className="text-[11px] font-semibold uppercase tracking-[0.2em] text-neutral-400">
                Help &amp; info
              </p>
              <ul className="mt-4 space-y-2.5">
                {INFO_LINKS.map((link) => (
                  <li key={link.href}>
                    <Link
                      href={link.href}
                      className="text-neutral-600 transition-colors hover:text-neutral-900"
                    >
                      {link.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          </nav>

          {/* Newsletter card */}
          <div className="lg:col-span-4">
            <div className="rounded-2xl border border-neutral-200 bg-neutral-50/70 p-5 text-center md:text-left">
              <NewsletterForm />
            </div>
          </div>
        </div>

        {/* Bottom bar */}
        <div className="mt-12 flex flex-col items-center justify-between gap-4 border-t border-neutral-200 pt-6 text-xs text-neutral-500 sm:flex-row">
          <p>© {new Date().getFullYear()} Luce Bianca. All rights reserved.</p>
          <div className="flex items-center gap-5">
            {LEGAL_LINKS.map((link) => (
              <Link
                key={link.href}
                href={link.href}
                className="transition-colors hover:text-neutral-900"
              >
                {link.label}
              </Link>
            ))}
          </div>
        </div>
      </div>
    </footer>
  );
}
