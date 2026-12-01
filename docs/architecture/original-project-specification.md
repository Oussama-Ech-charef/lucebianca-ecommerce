# Full Project Specification: Luce Bianca — T-Shirt E-commerce Platform

> Historical requirements, not current setup instructions. In particular,
> `api/config/database.php` is not loaded by the current API; use the DB_*
> environment variables as described in the root README.

> This file is written to be read by an AI coding assistant (Claude Code, Cursor...)
> and used as a complete reference to build the project step by step.

---

## 1. Overview

- **Brand name:** Luce Bianca
- **Domain:** lucebianca.co
- **Logo:** an ornate monogram letter "B" with a classic/upscale look (ornate, vintage, luxury feel)
- **Product:** t-shirts with custom designs and models (the owner handles the designs and artwork himself)
- **Developer:** the project owner himself, wants full specs + ready-to-use AI prompts

---

## 2. Tech Stack — Final ✅

| Part | Technology |
|---|---|
| Frontend | React + Next.js |
| Backend / API | PHP (OOP) — separate API from the frontend |
| Database | MySQL |
| Auth | JWT tokens between React and the PHP API + Google Sign-In (OAuth 2.0) as an extra registration/login option |
| Animation (Hero) | Framer Motion (or GSAP for more complex effects) |
| Sliders / Carousels | Swiper.js (product image gallery, featured-products slider on the homepage) |
| Image storage | Cloudinary (free 25GB plan) — automatic storage and optimization for product images; `product_images.image_url` stores only the Cloudinary URL |
| Hosting | VPS supporting PHP + MySQL, or split hosting (frontend on Vercel, backend on a VPS). **Testing phase: free hosting** (InfinityFree/000webhost for PHP+MySQL, Vercel free tier for Next.js). **Once ready to launch: move to paid VPS** (~$5/month, e.g. Hostinger or Contabo) |
| Domain (testing phase) | a free subdomain from the host (e.g. `lucebianca.infinityfreeapp.com`) — move to the real `lucebianca.co` at launch |

**Connection architecture:** React/Next.js (frontend) ⇄ REST API (PHP) ⇄ MySQL

---

## 3. Non-Functional Requirements — Very Important

These requirements must be present at every stage of development, not bolted on at the end:

### 3.1 Security — Mandatory
- **Database access: PDO is mandatory** (not `mysqli`) — using `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION` for proper error handling, with full Prepared Statement support via `bindParam`/`bindValue`
- **SQL Injection:** Prepared Statements (PDO) for every query without exception — never build SQL by string concatenation
- **One Database class (Singleton)** manages the PDO connection and is shared by all Repositories, instead of opening a new connection per query
- **XSS:** sanitize every input, escape every output (`htmlspecialchars` in PHP; React protects against most cases by default)
- **Authentication:** password hashing with `password_hash()` (bcrypt/argon2), JWT tokens with expiration, refresh tokens
- **CSRF protection** on sensitive forms
- **Rate limiting** on login, register, and the contact form (to prevent brute-force and spam)
- **Input validation** enforced strictly on every endpoint (server-side, not just client-side)
- **HTTPS** mandatory in production
- **Contact form:** full sanitization + rate limiting + honeypot or captcha against spam bots

### 3.2 Scalability
- **Caching:** Redis or file-based caching for frequent queries (product listings, categories)
- **Proper database indexing** on: `slug`, `category_id`, `product_id`, `order_id`, `user_id`
- **Connection pooling** between PHP and MySQL
- **CDN** for images and static assets (Cloudflare)
- **Lazy loading** for images and components on the frontend
- **Pagination** required on every API endpoint that returns a list (products, orders...)
- Next.js: use ISR (Incremental Static Regeneration) for product pages so they stay fast and SEO-friendly

### 3.3 Code Quality
- **PHP: OOP is mandatory** — MVC-like structure:
  - `Models/` (Product, Order, User, Category...)
  - `Controllers/` (ProductController, OrderController...)
  - `Repositories/` (separates database logic from business logic)
  - `Services/` (complex business logic, e.g. price calculation, stock updates)
  - `Core/` (Database connection class, Router, Auth middleware)
- **Composer autoloading** (PSR-4) instead of manual `require`
- **Clean code:**
  - Clear names for functions and variables (`getUserOrders()`, not `getData()`)
  - A docblock above every function: purpose, parameters, return value
  - One function = one responsibility (Single Responsibility)
  - No duplicated code (DRY) — shared/reusable functions
- **README.md** in the project explaining the structure and how to run it

### 3.4 SEO — Mandatory
- Server-side rendering / static generation in Next.js (not client-side rendering only)
- Dynamic meta tags per page (title, description, Open Graph, Twitter cards)
- Structured data (Schema.org `Product`, `Offer`, `BreadcrumbList`)
- Clean URLs (slugs): `/product/tshirt-classic-black`
- Dynamic `sitemap.xml` that updates automatically with every new product
- `robots.txt`
- Page speed optimization (Core Web Vitals): image compression, lazy loading, minification

### 3.5 Responsive Design — Mandatory (Mobile-First)
- Mobile-first design: start with the phone layout, then scale up to tablet/desktop
- Tap-friendly elements (large buttons, adequate spacing)
- Hamburger menu on mobile
- Responsive images (`srcset` / Next.js Image component)
- A simple, direct checkout flow on mobile

### 3.6 Hero Section
- **Background video** of the product, high quality — autoplay, muted, continuous loop
- **Scroll-triggered animation** with Framer Motion (`useScroll` + `useTransform`): elements (text, image, logo) move/scale/fade as the user scrolls down
- Light parallax between hero layers (the background moves slower than the foreground text)
- Upscale typography matching the classic feel of the logo
- Clear CTA ("Shop now")
- **Fallback:** a high-quality static image shown if the video fails to load (especially on mobile / slow connections)

### 3.6.1 Design System — Important
- **No default/generic UI styling** — inputs in particular need custom design matching Luce Bianca's upscale identity (fine borders, elegant focus states, typography consistent with the logo), not the default HTML input look
- The same principle applies to buttons, dropdowns, and forms generally (in both the storefront and the admin panel)
- Prefer a unified UI component library (Button, Input, Select, Card...) built with Tailwind CSS and reused across the whole project

### 3.6.1.1 Typography — Matching the Logo
The logo uses a classic, ornate serif typeface. Site typography should reflect the same feel, not a generic modern/tech font:

| Use | Suggested type | Examples (Google Fonts, free) |
|---|---|---|
| Large headings (Hero, H1, product names) | Classic serif matching the logo's feel | Playfair Display, Cormorant Garamond, Bodoni Moda |
| The "Casual Luxury" tagline / featured text | Elegant script/cursive (like the script under "LUCE BIANCA" in the designs) | Cormorant Italic, Playfair Display Italic |
| Body text (product descriptions, buttons, UI) | Simple, readable sans-serif | Inter, Poppins, Neue Montreal |

- Two fonts maximum (serif for headings + sans-serif for body text) to keep the site organized and fast-loading
- Fonts loaded via `next/font` (Next.js) for best performance and to avoid a "flash" on load

### 3.6.2 Avoiding an "AI-made" Look — Important
The design should feel original, not like a site thrown together quickly with AI tools. Avoid:
- **Large, exaggerated border-radius** on everything (buttons, cards, images) — use fine corners (2–6px) or fully sharp corners, depending on the brand's classic/upscale identity
- Random gradient backgrounds like the cliché purple-to-blue
- Generic, personality-less icon sets (emoji-style icons)
- Mechanically symmetric spacing and layout with no variation in size or visual focus
- Instead: draw from the logo's actual identity (classic typefaces, fine detail, strong black/white/gold contrast), and use deliberate typography and spacing instead of off-the-shelf templates

### 3.6.3 Header Behavior (Reference: apple.com)
- **Cart icon:** clicking it does not navigate to `/cart` directly — it opens a **dropdown/panel** over the current page showing the cart contents (thumbnail images, quantity, total price, "Checkout" button)
- **Search icon:** clicking it opens an **inline search input** in the header itself (like apple.com's "Search apple.com"), without navigating to a separate search page — results appear live as the user types
- **The product detail page `/product/[slug]` stays a normal, standalone page** (not a dropdown or modal) — this is the one exception

### 3.7 Payment Methods
- **Card** (CMI/Payzone)
- **Cash on Delivery (COD)**
- **Order via WhatsApp** — an alternative for customers who don't want to pay by card: an "Order via WhatsApp" button sends the cart details (products, sizes, colors, total) directly to the store's WhatsApp number via a `wa.me` link with a pre-filled message

### 3.7.1 Floating WhatsApp Button
- A fixed WhatsApp icon (`position: fixed`) in a bottom corner (right or left depending on site direction), visible on every page while scrolling
- WhatsApp's official brand color: green background `#25D366`, white icon
- Clicking it opens a WhatsApp conversation with the store's number (`wa.me/212XXXXXXXXX`) directly, with a pre-filled welcome message
- High z-index so it always stays above other elements, without covering important content (especially on mobile)

### 3.8 Additional Features — Required
- **Notification system:**
  - Order confirmation email (via PHPMailer) + shipping status updates
  - Optional WhatsApp notification for the customer
  - Admin notification on a new order or low stock
- **Reviews and ratings system:**
  - Star rating + text comment per product
  - Admin approves/rejects a review before it's published (to prevent spam)
  - Average rating shown on the product page (helps SEO as user-generated content)
- **Backup & Monitoring:**
  - Automatic daily database backup
  - Structured error logging (log file or Sentry)
  - Uptime monitoring (e.g. UptimeRobot)
- **Analytics and reporting dashboard:**
  - Google Analytics 4 + Meta Pixel
  - Monthly sales report inside the admin panel
  - Tracking of most-viewed/best-selling products
- **Wishlist and Newsletter:**
  - Customer wishlist (requires an account)
  - Email signup for offers
  - Abandoned cart reminder email

---

## 4. Database Schema (MySQL) — Full, Ready-to-Run SQL

> This script is ready to run directly (`mysql -u user -p database < schema.sql`).
> Every table has comments explaining its purpose, and every decision agreed on during
> the conversation is noted in the comments.
> Uses InnoDB (supports Foreign Keys + Transactions) and `utf8mb4` encoding (full Arabic and emoji support).

```sql
-- ============================================================
-- Luce Bianca — Database Schema
-- Engine: InnoDB | Charset: utf8mb4 (full Arabic support)
-- ============================================================

CREATE DATABASE IF NOT EXISTS lucebianca
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE lucebianca;

-- ------------------------------------------------------------
-- 1) users: customer accounts (Guest Checkout is available, so an account is not required)
-- ------------------------------------------------------------
CREATE TABLE users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100)  NOT NULL,
  email         VARCHAR(150)  NOT NULL,
  password_hash VARCHAR(255)  NOT NULL,  -- password_hash() with bcrypt/argon2, never plain text
  phone         VARCHAR(20)   NULL,
  created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_email (email)      -- prevents duplicate emails
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 2) admins: admin panel accounts — fully separate from users (security requirement)
-- ------------------------------------------------------------
CREATE TABLE admins (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(100)  NOT NULL,
  email         VARCHAR(150)  NOT NULL,
  password_hash VARCHAR(255)  NOT NULL,
  role          VARCHAR(30)   NOT NULL DEFAULT 'admin',
  created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_admins_email (email)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 3) categories: product categories
-- ------------------------------------------------------------
CREATE TABLE categories (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  slug       VARCHAR(120) NOT NULL,      -- for clean URLs (SEO)
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_categories_slug (slug)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 4) products: the base product (example: "Casual Luxury Tee")
--    meta_title / meta_description are required for SEO (agreed decision)
-- ------------------------------------------------------------
CREATE TABLE products (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(150)   NOT NULL,
  slug             VARCHAR(180)   NOT NULL,
  description      TEXT           NULL,
  base_price       DECIMAL(10,2)  NOT NULL,   -- DECIMAL, not FLOAT, to avoid rounding errors in prices
  category_id      INT UNSIGNED   NULL,
  is_active        TINYINT(1)     NOT NULL DEFAULT 1,  -- 0 = product paused (hidden from the site without being deleted)
  meta_title       VARCHAR(160)   NULL,
  meta_description VARCHAR(320)   NULL,
  created_at       TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_products_slug (slug),
  KEY idx_products_category (category_id),  -- index: fast filtering by category
  CONSTRAINT fk_products_category FOREIGN KEY (category_id)
    REFERENCES categories(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 5) product_variants: every color/size combination of a product
--    (example: Casual Luxury Tee - Black - M)
--    FIX: added a UNIQUE constraint on (product_id, size, color) to prevent
--    accidentally creating two identical variants for the same product.
-- ------------------------------------------------------------
CREATE TABLE product_variants (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id     INT UNSIGNED   NOT NULL,
  size           VARCHAR(10)    NOT NULL,   -- S, M, L, XL...
  color          VARCHAR(50)    NOT NULL,
  sku            VARCHAR(60)    NOT NULL,   -- unique stock reference
  price          DECIMAL(10,2)  NULL,       -- if NULL, fall back to the product's base_price
  stock_quantity INT UNSIGNED   NOT NULL DEFAULT 0,
  UNIQUE KEY uq_variant_sku (sku),
  UNIQUE KEY uq_variant_combo (product_id, size, color),  -- FIX: no duplicate size/color per product
  KEY idx_variant_product (product_id),     -- index: fast lookup of a product's variants
  CONSTRAINT fk_variant_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 6) product_images: multiple images per product (agreed requirement)
--    is_main = the image shown first on /shop
--    sort_order = display order in the gallery (Swiper.js)
-- ------------------------------------------------------------
CREATE TABLE product_images (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED  NOT NULL,
  image_url  VARCHAR(500)  NOT NULL,  -- Cloudinary URL only, never the image itself
  is_main    TINYINT(1)    NOT NULL DEFAULT 0,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  KEY idx_images_product (product_id),
  CONSTRAINT fk_images_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 7) orders: user_id can be NULL because of Guest Checkout
-- ------------------------------------------------------------
CREATE TABLE orders (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id          INT UNSIGNED  NULL,       -- NULL = guest order, no account
  status           ENUM('pending','processing','shipped','delivered','cancelled')
                     NOT NULL DEFAULT 'pending',
  total_amount     DECIMAL(10,2) NOT NULL,
  shipping_address VARCHAR(255)  NOT NULL,
  customer_name    VARCHAR(100)  NOT NULL,
  phone            VARCHAR(20)   NOT NULL,
  payment_method   ENUM('card','cod','whatsapp') NOT NULL,  -- the agreed-on options
  payment_status   ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
  created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_orders_user (user_id),
  KEY idx_orders_status (status),           -- index: fast filtering in the admin panel
  CONSTRAINT fk_orders_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 8) order_items: line items of each order (product + chosen quantity)
--    price_at_purchase: records the price at purchase time, even if the price
--    changes later.
--    NOTE ON FIX: this table intentionally uses ON DELETE RESTRICT on
--    product_variant_id so a variant that has been ordered can never be
--    hard-deleted. See the "Issues found & fixed" notes below for how this
--    interacts with product_variants' CASCADE rule.
-- ------------------------------------------------------------
CREATE TABLE order_items (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id           INT UNSIGNED  NOT NULL,
  product_variant_id INT UNSIGNED  NOT NULL,
  quantity           SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  price_at_purchase  DECIMAL(10,2) NOT NULL,
  KEY idx_items_order (order_id),
  KEY idx_items_variant (product_variant_id),  -- FIX: explicit index, product lookups by variant stay fast
  CONSTRAINT fk_items_order FOREIGN KEY (order_id)
    REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_items_variant FOREIGN KEY (product_variant_id)
    REFERENCES product_variants(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 9) coupons: discount codes (optional)
-- ------------------------------------------------------------
CREATE TABLE coupons (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(40)   NOT NULL,
  discount_type  ENUM('percentage','fixed') NOT NULL,
  discount_value DECIMAL(10,2) NOT NULL,
  expires_at     DATETIME      NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  UNIQUE KEY uq_coupons_code (code)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 10) contact_messages: messages from the /contact form
--     is_read: powers the read/unread flag in /admin/messages
-- ------------------------------------------------------------
CREATE TABLE contact_messages (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name       VARCHAR(100) NOT NULL,
  email      VARCHAR(150) NOT NULL,
  message    TEXT         NOT NULL,
  is_read    TINYINT(1)   NOT NULL DEFAULT 0,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 11) reviews: customer reviews — is_approved gates publishing until admin approves
-- ------------------------------------------------------------
CREATE TABLE reviews (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id  INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NULL,
  rating      TINYINT UNSIGNED NOT NULL,  -- 1 to 5
  comment     TEXT         NULL,
  is_approved TINYINT(1)   NOT NULL DEFAULT 0,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_reviews_product (product_id),
  CONSTRAINT fk_reviews_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE,
  CONSTRAINT fk_reviews_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT chk_reviews_rating CHECK (rating BETWEEN 1 AND 5)  -- guards against out-of-range ratings
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 12) wishlist: customer wishlist
-- ------------------------------------------------------------
CREATE TABLE wishlist (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NOT NULL,
  created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_wishlist_user_product (user_id, product_id),  -- prevents the same product being added twice
  CONSTRAINT fk_wishlist_user FOREIGN KEY (user_id)
    REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_wishlist_product FOREIGN KEY (product_id)
    REFERENCES products(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 13) newsletter_subscribers: email signups for offers
-- ------------------------------------------------------------
CREATE TABLE newsletter_subscribers (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email         VARCHAR(150) NOT NULL,
  subscribed_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_newsletter_email (email)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 14) settings: store settings (key-value) — powers /admin/settings
--     All settings (shipping, payment, notifications, SEO...) are stored
--     here and read live by the site.
-- ------------------------------------------------------------
CREATE TABLE settings (
  setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,  -- example: 'shipping_free_threshold'
  setting_value TEXT         NULL,                   -- the value (text, number, or JSON)
  updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;
```

### Important notes on the SQL (so nothing breaks)

- **Every foreign key is explicit** (`fk_...`) — deleting a product cascades to delete its images and variants (`ON DELETE CASCADE`), while old orders stay intact even if the customer account is deleted (`ON DELETE SET NULL`) — this matters for legal/accounting record-keeping
- **`DECIMAL(10,2)` for prices**, not `FLOAT` — avoids rounding errors in financial calculations (a classic e-commerce bug)
- **Indexes** are added on every column that gets filtered often (`slug`, `category_id`, `product_id`, `user_id`, `status`) — this is what keeps the site fast as data grows (the scalability requirement)
- **`ENUM`** for order status and payment method — blocks any invalid value from ever reaching the database (extra protection at the database layer, on top of PHP-side validation)
- Run this script **once** at the start; later changes should be separate, numbered migration files (`.sql`) so the history of changes is traceable

---

## 4.1 Issues Found & Fixed During This Review

Two real problems were found while translating and re-checking the schema; both are already fixed above:

1. **Foreign key conflict (the important one).** `order_items.product_variant_id` uses `ON DELETE RESTRICT` — intentional, so a variant that has ever been sold can't be hard-deleted, protecting order history. But `product_variants.product_id` uses `ON DELETE CASCADE` from `products`. Put together: deleting a **product** that has a variant with past orders would trigger MySQL to try cascading the delete down to that variant, hit the RESTRICT rule on `order_items`, and fail with a foreign key error. **Fix:** since the project already has a soft-delete mechanism (`products.is_active`), the admin UI should only allow hard-deleting a product when it has zero rows in `order_items` for any of its variants — otherwise force "Deactivate" instead of "Delete". Worth adding as a check in the `ProductController`/`ProductRepository` before calling `DELETE`.
2. **Missing uniqueness guard on variants.** Nothing stopped the admin panel from accidentally creating two identical variants (same product, same size, same color) — the SQL now has `UNIQUE KEY uq_variant_combo (product_id, size, color)` to prevent that.

Nothing else in the schema, endpoints, or page list conflicts with what was agreed on earlier in the conversation.

---

## 5. API Endpoints (PHP REST API)

### Public
```
GET    /api/products              # with filtering + pagination (returns only is_active = 1 products)
GET    /api/products/{slug}       # returns 404 if the product is is_active = 0
GET    /api/categories
POST   /api/cart
POST   /api/orders
GET    /api/orders/{id}
POST   /api/auth/register
POST   /api/auth/login
POST   /api/auth/google              # register/login via Google OAuth
POST   /api/contact               # contact form (rate-limited)
```

### Admin (protected by JWT + role check)
```
GET    /api/admin/products
POST   /api/admin/products
PUT    /api/admin/products/{id}
DELETE /api/admin/products/{id}
POST   /api/admin/products/{id}/images   # upload multiple images
GET    /api/admin/orders
PUT    /api/admin/orders/{id}
GET    /api/admin/dashboard-stats
```

---

## 6. Site Pages (Frontend)

- `/` — homepage (professional hero section + featured products)
- `/shop` — all products + filtering (category, size, color, price) + pagination
- `/product/[slug]` — product detail page (multi-image gallery, size/color selection)
- `/cart` — every added product shown with its image, chosen color/size, and price, with a **quantity selector** (+/-) per product so the customer can adjust quantity directly (capped by that variant's available stock), and a remove button
- `/checkout` — **Guest Checkout enabled**: the customer can complete a purchase without creating an account (just name, phone, shipping address), with an optional prompt to create an account after the order is placed
- `/order-confirmation`
- `/account` — customer's orders and info
- `/login`, `/register` — with a "Sign in with Google" button (free, Google OAuth 2.0) alongside the regular email/password method
- `/contact` — contact form (protected from spam)
- `/about` — about the Luce Bianca brand (the story, the "Casual Luxury" philosophy, brand vision)
- `/size-guide` — size guide (a chart in centimeters per size, guidance on choosing the right size for oversized fits)
- `/shipping` — shipping info (supported regions, prices, expected delivery time, free-shipping threshold if any)
- Simple legal pages: `/returns` (return/exchange policy), `/terms` (terms and conditions), `/privacy` (privacy policy)

## 7. Admin Panel — `/admin`

- `/admin/login`
- `/admin/dashboard` — overview stats **with charts**: daily/monthly sales (line/bar chart), best-selling products, order status breakdown, site visitor count if possible (suggested library: Chart.js or Recharts with React)
- `/admin/products` + `/admin/products/new` (multi-image upload, sizes, colors) — every product has an "Activate / Deactivate" toggle tied to `is_active`: when paused, it disappears from `/shop` and `/product/[slug]` immediately without being deleted from the database (its history and images stay intact, and it can be reactivated any time)
- `/admin/orders` — change order status
- `/admin/customers`
- `/admin/categories`
- `/admin/reviews` — approve/reject reviews
- `/admin/messages` — list of messages submitted from the `/contact` form, with a read/unread flag and the ability to reply by email directly
- `/admin/settings` — a complete, fully functional settings page (every setting is stored in the database and actually affects the live site, not a placeholder UI):
  - **Store info:** brand name, logo, email, official phone/WhatsApp number, address
  - **Shipping settings:** supported regions, shipping cost per region, free-shipping threshold
  - **Payment settings:** enable/disable each payment method (Card/COD/WhatsApp), CMI/Payzone API keys
  - **Notification settings:** enable/disable email and WhatsApp notifications per event (new order, status change, low stock)
  - **Admin account management:** add/remove other admins, roles
  - **Coupons:** create and manage discount codes
  - **General SEO:** default site meta title/description, Google Analytics/Meta Pixel linking
  - Every change on this page is stored in the `settings` (key-value) table and read live by the site (not values hardcoded in the codebase)

---

## 8. Suggested Roadmap

1. Project setup (Next.js + PHP API skeleton with OOP structure + MySQL)
2. Database schema + migrations
3. PHP: core classes (Database, Router, Auth/JWT middleware)
4. Admin auth + product CRUD (with multi-image upload)
5. Storefront: product listing + product detail page (SEO-ready)
6. Professional hero section with Framer Motion
7. Cart and checkout
8. Payment (CMI/Payzone + COD)
9. Order management in the admin panel
10. Security: full review (SQLi, XSS, rate limiting, HTTPS)
11. SEO: sitemap, meta tags, structured data
12. Performance and responsive testing across devices

---

## 9. Decision Status

| Decision | Status |
|---|---|
| Frontend framework | ✅ React/Next.js |
| Backend | ✅ PHP (OOP) |
| Database | ✅ MySQL |
| Multiple images per product | ✅ Confirmed |
| SEO | ✅ Mandatory |
| Scalability | ✅ Mandatory |
| Security (XSS, SQLi, auth) | ✅ Mandatory |
| Clean code / OOP | ✅ Mandatory |
| Responsive / mobile-first | ✅ Mandatory |
| Hero section with animation library | ✅ Mandatory |
| Ready-made prompts | ⏳ On hold — project still being expanded |
| PDO for database access | ✅ Mandatory |
| Payment methods (Card / COD / WhatsApp) | ✅ Confirmed |
| Reviews, Wishlist, Newsletter, Notifications, Backup, Analytics | ✅ Mandatory |
| Dashboard charts + contact messages page | ✅ Mandatory |
| Custom input/UI design (not default) | ✅ Mandatory |
| Google Sign-In | ✅ Confirmed |
| Hero video / scroll animation | ✅ Confirmed |
| Cookie consent banner | ✅ Confirmed |
| Distinct color/design per alert type | ✅ Confirmed |
| Complete, functional admin settings page | ✅ Confirmed |
| No "AI-made" design look | ✅ Confirmed |
| Product activate/deactivate toggle | ✅ Confirmed (already existed via `is_active`) |
| Typography matching the logo | ✅ Confirmed |
| Floating WhatsApp button | ✅ Confirmed |

## 10. Real Design Examples (Reference for Data Structure)

The project owner already has finished designs under the Luce Bianca brand. These examples show how the data should be structured (one product = multiple front/back images + multiple possible colors of the same design):

| Product (suggested name) | Color | Front image | Back image | Design |
|---|---|---|---|---|
| Casual Luxury Tee | Black | ✅ small logo on chest | — | "LUCE BIANCA / Casual Luxury" text |
| Casual Luxury Tee | Grey | ✅ small logo on chest | ✅ same text, large, on back | "LUCE BIANCA / Casual Luxury" text |
| Monogram Tee | Light blue | ✅ B monogram on chest | ✅ small monogram + large "LUCE BIANCA" on back | Monogram + brand name |
| Vintage Objects Tee | White | ✅ small graphic on chest | ✅ same graphic, large, on back | Vintage-style illustration (tennis racket, antique pistol, money bag...) + "luce. BIANCA" |

**Structural takeaway:** every "product" has one or more variants (colors), and every variant should have at least a front and a back image (stored in `product_images` with `sort_order` so the front image appears first).

---

## 11. Repository Structure & Documentation Convention

The actual project codebase (not this spec file) should include a `docs/` folder at its root. Any analysis, architectural decision, or important addition made during development should be documented there as a markdown file, so the project stays self-explanatory as it grows. Suggested starting point:

```
project-root/
├── docs/
│   ├── decisions/        # short .md notes for notable architecture/decision changes
│   ├── analysis/         # any deeper analysis done during development (performance, security review, etc.)
│   └── README.md         # index pointing to the other docs
├── src/ (or app/, pages/...)
├── ...
```

- Each doc: short, dated, one topic per file (e.g. `2026-09-payment-integration.md`)
- This `docs/` folder lives inside the actual codebase and gets committed to git — it's separate from this spec file, which stays the single master reference for the initial build.

---

## 12. .gitignore

Add this at the project root so credentials and generated files never get pushed to git:

```
# ============================================================
# Luce Bianca — .gitignore
# ============================================================

# --- Secrets / environment variables (the important part) ---
.env
.env.local
.env.*.local
.env.production
.env.development
config/database.php      # if DB credentials are hardcoded here
config/secrets.php

# --- Node.js / Next.js ---
node_modules/
.next/
out/
build/
.turbo/
*.tsbuildinfo
next-env.d.ts

# --- PHP / Composer ---
vendor/
composer.lock

# --- Logs ---
*.log
logs/
storage/logs/

# --- Uploaded files (local, not Cloudinary) ---
public/uploads/
uploads/

# --- Database dumps / backups ---
*.sql.bak
*.sqlite
backups/

# --- OS / Editor files ---
.DS_Store
Thumbs.db
.vscode/
.idea/
*.swp

# --- Testing / coverage ---
coverage/
.nyc_output/

# --- Cache ---
.cache/
.eslintcache
```

---

*This file updates as the project owner adds new details. Ready-made prompts will be built once all requirements are finalized. This is the single master spec file — everything discussed for this project lives here, not split across separate files.*
