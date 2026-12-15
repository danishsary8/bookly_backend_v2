# Dropshipping plan (draft, waiting for owner "confirm")

Written 2026-12-15. Status: **plan only, no code yet.** Frontend copy of the summary: `bookly_frontend/docs/DROPSHIP.md`.

## 1. The idea in one sentence

One codebase, two shops. A single setting, `DROPSHIP_ENABLED`, decides which shop the code behaves as.

| | Current shop (today) | Dropship shop (new) |
|---|---|---|
| Code | `main` branch | **the same** `main` branch |
| Backend server | current Render service | a new Render service |
| Database | current Neon database | a **new, empty** database |
| Frontend | current Vercel project | a new Vercel project |
| `DROPSHIP_ENABLED` | `false` (default, nothing to set) | `true` |
| Customers, orders, books | its own | its own (never shared) |

## 2. How "the difference" is handled (step by step)

### Step A: one setting in `config/shop.php`

```php
'dropship_enabled' => (bool) env('DROPSHIP_ENABLED', false),
```

If nobody sets the variable, it is `false`. So the current shop needs **no change at all**.

### Step B: the backend checks the setting in three places only

1. **New routes** are wrapped in a `dropship` middleware. When the setting is off, they answer `404 Not Found`, as if they didn't exist.
   ```php
   Route::middleware('dropship')->prefix('staff/supplier-orders')->group(...);
   ```
2. **Existing logic** (checkout, book page data) gets small "only if on" checks.
   ```php
   if (config('shop.dropship_enabled') && $cart->hasDropshipLines()) {
       // dropship rule, e.g. "pay by KHQR first"
   }
   // otherwise: exactly today's code path
   ```
3. **New database columns are nullable, and new tables are separate.** The current shop's database gets them too (migrations run everywhere), but they stay empty and nothing reads them while the setting is off.

### Step C: the frontend asks the backend; it has no setting of its own

The frontend already calls `GET /api/v1/shop/features` (today it returns `referrals`). That gains one field:

```json
{ "data": { "referrals": false, "dropship": false } }
```

- Current frontend → current API → `dropship: false` → dropship menus and labels stay hidden.
- New frontend → new API (`VITE_API_BASE_URL` points to the new server) → `dropship: true` → they appear.

So the **same frontend build** works for both shops. Only `VITE_API_BASE_URL` differs.

### Step D: the safety net (every phase)

- The full backend suite (1,060+ tests) runs with the setting **off**, so the current shop is proven unchanged.
- New tests run with the setting **on**, plus a test that each new route returns 404 while it's **off**.
- Frontend: lint, typecheck, tests and build, then a browser check of home, book, cart, checkout and admin with the setting off, and the new pages with it on.

### Step E: the rule for every developer and tool

> Every dropship change must be either **new** (new table, route or page behind the flag) or **guarded** (`if dropship_enabled`). No existing behaviour may change while the flag is off.

## 3. What "dropship item" means (owner decision #1)

A book format (`book_variant`) is a **dropship item** when `fulfilment = 'dropship'` and it has a supplier. You don't hold the book in stock: you buy it from the supplier after the customer pays.

## 4. Phases

Each phase is one branch per repo, with tests and a browser check, then the owner merges.

| Phase | What | Backend | Frontend |
|---|---|---|---|
| **0. Switch** | The flag, middleware and features field | `shop.dropship_enabled`, `dropship` middleware, `/shop/features` → `dropship` | `useShopFeatures()` gains `dropship` |
| **1. Link books to suppliers** | Who supplies each format, how long it takes | Nullable columns on `book_variants`: `fulfilment` (`stock`/`dropship`, default `stock`), `supplier_id`, `supplier_sku`, `lead_time_days`; on `suppliers`: `default_lead_time_days`. CSV import gains these columns. | Admin book form: "Fulfilment" and "Supplier" fields (only when on). Book page: "Ships in 3–5 days" for dropship items. |
| **2. Pay first** | No COD for dropship items, so you never buy a book the customer refuses | Checkout preview returns `requires_prepayment`; checkout refuses COD when the cart has dropship lines | Checkout hides COD with a short explanation |
| **3. Supplier orders** | Your "what to buy today" list | New tables `supplier_orders` (supplier, status `to_order → ordered → received` / `cancelled`, total cost, dates, staff) and `supplier_order_items` (order item, variant, qty, unit cost). A paid customer order with dropship lines creates or extends a draft per supplier. Telegram alert to staff. | Admin → **Supplier orders**: list grouped by supplier, mark ordered/received, print or copy the list to send to the supplier |
| **4. Supplier can't deliver** | Out of stock at the supplier | Cancel a line → customer order line cancelled, refund recorded (KHQR refunds are paid by hand, as returns are today), customer email | Admin button + customer order page shows the cancelled line |
| **5. Money** | Never sell at a loss | Warn when price < cost + delivery; profit report uses supplier-order cost for dropship lines | Warning on the admin price field; profit report column |
| **6. Shop texts** | Terms, Shipping, FAQ wording for dropshipping | none | Extra sections shown only when on |
| **7. Launch (owner)** | Second shop online | Docs: env list for the new Render service | Docs: new Vercel project |

## 5. Owner's part for the second shop (Phase 7)

- New Neon database (or a Neon branch) for the dropship shop.
- New Render service from the same repo: copy the env, then change `DB_*`, `APP_URL`, `SHOP_URL`, `CORS_ALLOWED_ORIGINS`, and set `DROPSHIP_ENABLED=true`.
- New Vercel project from the same frontend repo with `VITE_API_BASE_URL` = the new API.
- Its own KHQR business account, Bakong token, email sender and (later) domain.
- Legal: business registration and e-commerce permit (Ministry of Commerce), tax ID (GDT), written supplier agreements. Check these with a local accountant.

## 6. Decisions needed before Phase 0

1. **Dropship item rule:** an explicit `fulfilment = dropship` field per format (recommended), or "any format with a supplier and 0 stock"?
2. **Who delivers:** supplier → you → your courier (recommended; the supplier never sees customer data), or supplier delivers straight to the customer?
3. **COD for dropship items:** not allowed (recommended), or allowed below a small amount?
4. **Name and brand** of the second shop (same "Bookly" or a different name)?

## 7. Not part of this plan

The out-of-date **Terms page** text on the current shop ("KHQR isn't available yet") is a fix to the current shop, so it is not behind the flag. It goes on its own small branch, only if the owner asks.
