# API Reference (v1)

Storefront notifications: `GET /promotions/announcements` returns up to 20 active published promotions, including their existing shop destination and public discount details. Scheduled, hidden, expired, and unavailable linked discounts are excluded. `GET /order-notifications` returns up to 30 order status updates (including order placed) from the last 60 days for the verified customer's own orders. Each update contains `id`, `order_id`, `order_number`, `status`, `created_at`, and `read`. `POST /order-notifications/{event}/read` is idempotent, returns 204, and refuses shared demo writes.


Order ratings: `GET/POST/PATCH /orders/{id}/rating` require verified ownership; writes refuse demo accounts and are limited to 10/minute. POST is delivered-only and once per order; PATCH closes exactly seven days after first creation. Body: stars 1–5, optional nullable plain comment (500 characters). Hidden comments stay hidden through edits. `GET /staff/ratings?stars=1&page=1` and `POST /staff/ratings/{id}/hide` require reviews:manage/admin; hiding is audited. Newly low (1–2) ratings notify staff and Telegram without comments/customer information. `GET /store-rating` returns `{data:null}` below ten ratings, otherwise average/count cached one hour; hidden comments' stars still count. Dashboard insights add `order_ratings: {average, count}` for ratings created in the selected period. Public APIs never expose comments. Existing verified book reviews remain unchanged.

Reading lists: verified customers use `GET/POST /reading-lists`, `PATCH/DELETE /reading-lists/{id}`, `POST /reading-lists/{id}/books` (`book_id`, optional nullable plain `note` ≤1000 and `position` 0–199), and `DELETE /reading-lists/{id}/books/{book}`. Create requires plain `title` ≤100, optional nullable plain `description` ≤2000 and `is_public` (default false). Writes: 20/minute per customer; shared demo writes refused. Ownership failures return 404. Customer-row/list-row locks enforce at most 20 lists and 200 distinct books per list, including concurrent writes. Repeated book adds update rather than duplicate; position moves reorder entries. Slugs are immutable random ULIDs.

`GET /lists/{slug}` is public only; private, missing, inactive/closed-owner lists return 404 even when another customer is signed in. It exposes `owner_first_name` only, never customer id/email. Hidden/deleted books are omitted. `POST /lists/{slug}/cart` adds one cheapest available format per visible book in one request using existing cart limits; already-in-cart and unavailable books are skipped, with `{added, skipped}` counts. No stock is reserved by a cart. `GET /lists/staff-picks` shows up to six public picked lists; staff with catalog view/admin use `GET /staff/reading-lists` (latest 100 public lists) and `PATCH /staff/reading-lists/{id}` with `is_staff_pick` (audited, 20 writes/minute). Making a list private clears staff-pick status immediately. Account export includes reading lists; account closure removes them with their entries.

Cart delivery estimates reuse `POST /checkout/preview`: optional `delivery_area: phnom_penh|provinces` applies only when no selected/default saved address exists. `has_delivery_address` tells the cart whether to show that chooser. Existing shipping fees, province rates, discounts, free-shipping threshold and working-day/cutoff calendar remain authoritative. Future-release carts estimate from the latest release date; backorder carts have no calendar estimate until stock arrival is known, and retain `shipping_notice`. Estimates reserve no inventory and create no address.

Purchase gifts: `GET /staff/gifts` requires catalog view/admin; `POST /staff/gifts` and `PATCH /staff/gifts/{id}` require admin and audit changes. Fields: required `name_en`, `name_km` (plain text, max 100), `stock` (0–1,000,000), optional nullable HTTP(S) `image_url`, `is_active`. PATCH fields are optional; stock writes lock the gift. Gifts are never books or sale lines. No delete endpoint preserves inventory/history.

Offers accept `type: gift`, `gift_id`, `gift_quantity` (1–100, default 1), `min_quantity` (1–20, default 1), optional positive `min_subtotal` (matching pre-discount subtotal instead of quantity), and existing dates/targets/use limits. Gift percent is 0. One eligible gift (lowest offer id) combines with the existing offer-or-coupon monetary winner. Inactive, ended, insufficient-stock and unmatched offers apply no gift and cause no checkout error. Cart/checkout preview return nullable `free_gift`; order/invoice/packing documents retain `{id, offer_id, name_en, name_km, quantity, limited}` snapshots. Checkout locks offers then gift stock inside the existing order transaction, decrements once, and cancellation restores once. Low-gift-stock notifications (at most 5 left) use `low_gift_stock` with `gift_id` and message. A gift is physical: even an ebook cart with a gift uses existing delivery rates; if the last gift has gone, checkout recalculates without its shipping requirement. Telegram alerts include the packing instruction without a gift price.

`GET /catalog/rows`: public, catalogue rate limit; optional `category_id` gives only best sellers in that category and descendants. `data` contains nonempty `{id, total, books}` rows, at most 12 books each. Fixed ids: `best_sellers` (quantities in non-cancelled, non-deleted orders placed in 30 days, positive sales only), `new_arrivals` (newest books), `coming_soon` (active future format release, soonest first), `ebook_deals` (active ebooks strictly under $5, cheapest first). Ids/totals cache 15 minutes; visibility, prices and stock are read fresh. Total is the cached matching count. Frontend translates titles. `GET /books` adds `coming_soon=1` and `sort=release_soon`; `best_selling` now uses the same 30-day period as the row.
`GET /catalog/upcoming`: public, catalogue rate limit. Storefront "Coming soon": up to 12 books, soonest first. Pre-orders (visible book, an active format with a future `release_date`) and announcements (status `scheduled`, `publish_at` in the future; not public yet, so no detail page). Each item is a book card plus `coming_on` (Y-m-d, the earlier of first future release date and publish date) and `announced` (bool).

Shop signals: book cards/detail expose nullable `sold_count` (copies in non-cancelled, non-deleted orders in the last 90 days, minimum 5, cached one hour). `low_stock_remaining` on cards, variants and cart lines is a real count from 1 through `config/shop.php` `low_stock_badge` (default 5), otherwise null. Cards use the cheapest active format (id breaks price ties); variants/cart use that format. Digital, pre-order, backorder and out-of-stock formats never advertise low stock. Existing `offer.ends_at` is the source for a Limited label; open-ended percentage offers must not display it.

Base URL: `/api/v1`. Send `Accept: application/json`. Authenticated calls send `Authorization: Bearer <token>`.
Errors: `{"message": "..."}`; validation errors are 422 with `{"message", "errors": {"field": ["..."]}}`. 401 = not logged in / bad credentials, 403 = not allowed (wrong token type, email not verified, 2FA not set up), 429 = rate limited (see `Retry-After`). A 500 only says `{"message": "Server Error"}`.

Interactive reference: open **`/docs`** (Swagger UI over `/openapi.yaml`; the site root `/` redirects there). A test fails if a route is added without documenting it there.

Every response carries **`X-Request-Id`** (a UUID, or your own `X-Request-Id` if you send a safe one of 8-100 chars `A-Z a-z 0-9 . _ -`). It is in every log line and Sentry report, so quote it when reporting a problem.

Browsers: only origins in `CORS_ALLOWED_ORIGINS` may call the API. The frontend can read `X-Request-Id`, `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`, `Idempotent-Replayed` and `Content-Disposition`.

## Platform
| Method | Path | Notes |
| --- | --- | --- |
| GET | /ping | `{"status":"ok","version":"v1"}` |
| GET | /health | `{"status":"ok"}` (HTTP 200) or `{"status":"fail"}` (HTTP 503). Public health check for uptime monitors without exposing internal infrastructure details. Side-effects (such as Telegram webhook auto-repair) run automatically. Detailed diagnostic health metrics are restricted to admins via `GET /staff/health`. |

## Customer auth
| Method | Path | Body | Notes |
| --- | --- | --- | --- |
| GET | /auth/options | — | `{ telegram }`: true once `TELEGRAM_BOT_TOKEN` is set (sign-up, sign-in and Facebook then offer Telegram) |
| POST | /auth/register | name, email (optional with `verify_by=telegram`), password, password_confirmation, phone?, verify_by? (`email`/`telegram`), locale? (`en`/`km`), turnstile_token* | 201 + token + `verify_by`. `email`: sends a 6-digit code (phone? is just a contact number). `telegram` (422 on `verify_by` while the bot is off): no code and no typed number; the website continues with `POST /auth/telegram/phone`, and the number shared in the bot verifies the account (it then signs in with Continue with Telegram). With `telegram` a typed email is not saved yet: it gets an email-change code and `pending_email` is in the answer (and on `GET /me`); `POST /me/email/verify` adds it. An email sign-up takes over an email whose sign-up was never verified (new name/password, old sessions and codes cancelled) and takes an unproven copy off a phone account (security review 2026-10-15); a proven email or a deactivated or deleted account keeps it (422 "An account with this email already exists…"). Forgot/reset password never works through an unproven email on a phone account. | **New passwords** (sign-up, reset, change; staff reset; `admin:create`): 8+ characters with letters and numbers, and not in a known data leak (Have I Been Pwned range API, only the first 5 characters of the SHA-1 hash are sent; if it cannot be reached within 5 s the password is allowed). 422 on `password`: "This password has appeared in a known data leak…".
| POST | /auth/login | email, password, turnstile_token* | token (7 days). Every customer sign-in (password, Google, Facebook, Telegram, phone code) records the device (browser + system); a sign-in on a device the account never used sends a "New sign-in" email (not for the first device, the demo account, or Telegram sign-ins, which email on their own) |
| POST | /auth/logout | — | auth |
| POST | /auth/verify-email | code | auth. The first verification of an account (email code, Telegram phone, verified social email) sends one welcome email. A code is thrown away after 5 wrong guesses (ask for a new one) |
| POST | /auth/resend-verification | turnstile_token* | auth, 3 per 10 min per visitor. A new email code; 422 on `email` when the account has none |
| POST | /auth/forgot-password | email, turnstile_token* | always 200 |
| POST | /auth/telegram | — | **Continue with Telegram** (free Bookly bot). 201 `{url, key, expires_at}`: open `url` (t.me/<bot>?start=…), tap "Share my phone number", and poll `/auth/telegram/status` with `key` (private to this browser). Signs in the active account that proved the shared +855 number. 10 links per 10 min per visitor; 503 while `TELEGRAM_BOT_TOKEN` is empty. |
| POST | /auth/telegram/phone | password (verified accounts that have one) | auth. Same, to confirm or change the signed-in customer's number: the shared number is saved as verified (and as the contact number), which also verifies a new account. A number on another account (closed ones too) is refused.. Once the account is verified, a new number is a new way in: **New way in** (security review 2026-10-15): accounts with a password type it; accounts without one must have signed in within the last 10 minutes, else 403 `reason: sign_in_again` "For your safety, sign in again first, then try this within 10 minutes." The verified email is told when a number is added. |
| POST | /auth/telegram/status | key | `{status: pending}`, `{status: failed, message}` (no account with this number, number on another account, not +855, deactivated) or `{status: done, customer}` (+ `token`, `expires_at` for a sign-in; handed out once). 404 for an unknown or expired key (links live 10 minutes). |
| POST | /auth/phone/code | phone, turnstile_token* | **Sign in with a code from Telegram** (owner, 2026-10-31). Always 202 `{message, expires_in_minutes: 10}` "If this number has a Bookly account linked to Telegram, we sent a sign-in code there…", whatever the number (the account lookup, code and Telegram message happen after the response). Only reaches numbers whose owner opened the bot before (`telegram_chat_id`); others use `POST /auth/telegram` once. 422 not a +855 number; 429 per number 1/min and 5/hour, per IP 10 per 10 min; 503 while the bot is off. |
| POST | /auth/phone/verify | phone, code | 200 `{customer, token, token_type, expires_at}`. 422 "That code is wrong or has expired…" (also for an unknown number). Codes last 10 minutes, a new one cancels the old, 5 wrong guesses kill a code; 5 tries a minute per number+IP. The bot then confirms in the chat with "Sign me out everywhere" (24 h) and a verified email gets a security notice. |
| POST | /telegram/webhook | Telegram update | Called by Telegram only (header `X-Telegram-Bot-Api-Secret-Token`, set by `php artisan telegram:webhook`); 404 otherwise. Replies are Bot API calls (`sendMessage`, `sendPhoto`, `editMessageText`, `answerCallbackQuery`) made during the request; the webhook always answers 204 unless the secret is wrong. Private messages and button taps (`callback_query`) that the sign-in, phone and support flows do not use go to the **Telegram shop** (2026-12-18, physical books only): search, best sellers, new arrivals, the shop helper, cart (the website cart), checkout with a saved address or a new one added in the bot (province buttons, then the street address typed in one message; recipient and phone from the account; same 10-address limit as the website), cash on delivery or KHQR (the QR comes as a photo; "I've paid" checks it), and My orders. A chat must be connected first by sharing its phone number (verified Bookly accounts only; when no account holds the number at all, **✨ Create my Bookly account** makes a phone-only account with that Telegram-proven number, like a Telegram sign-up on the website; sets `customers.telegram_shop_chat_id`, one account per chat, and `telegram_chat_id`; the website's order-updates link alone does not allow shopping; `/connect` switches account; `/cart` and `/orders` work like the menu buttons, and `telegram:webhook` also lists the commands in Telegram's menu (English and Khmer); `DELETE /me/telegram` ends both). Each update is handled once (`update_id`); a Pay tap uses the idempotency key `tg-{chat}-{message}`, and its button carries the total it showed: if the cart or price changed since, the bot shows the new totals instead of placing. Orders placed there have `source: telegram` and turn on Telegram order updates. Security review 2026-10-15: the bot asks "Sign in to Bookly?" with **✅ Yes, sign me in (share my number)** and **❌ No, it wasn't me** (No cancels the link: status `failed`, no token). After a Telegram sign-in the bot offers **🚪 Sign me out everywhere** for 24 hours (revokes every token of that account and cancels a sign-in the website hasn't collected yet), and the verified email gets a "New sign-in to Bookly with Telegram" notice. |
| POST | /auth/reset-password | email, code, password, password_confirmation | revokes all tokens, emails a security notice |
| POST | /auth/social/{google\|facebook} | access_token | 201 new / 200 returning (matched by the provider's account id). An email that already has a verified or closed account is **not** linked: 409 "This email already has a Bookly account. Sign in with your email and password instead." (names how that account signs in). An unfinished sign-up with that email becomes the social account (its password and sessions are removed). 401 unless the token was issued to our app (`GOOGLE_CLIENT_ID` / `FACEBOOK_CLIENT_ID`; off until set). Google email must be verified by Google (else 422). **New Facebook accounts confirm a phone number in the Telegram bot, or give an email (owner, 2026-10-08):** the first call answers 422 `{ needs: "phone", profile: { name, email }, telegram }`; call again with the same access_token + `verify_by` (`telegram` / `email`) + email (required with `email`) + turnstile_token*. The email counts as verified only if it's the one Facebook gave. The answer's `verify_by` says what is next: `telegram` (`POST /auth/telegram/phone`), `email` (a code was sent) or null (Facebook's email already verifies the account). |

\* `turnstile_token`: the Cloudflare Turnstile token from the form. Required (422 `turnstile_token` "We couldn't check that you're a person…") once `TURNSTILE_SECRET_KEY` is set; ignored while it's empty. Checked with Cloudflare's siteverify and the visitor's IP; if Cloudflare can't be reached the request is refused.
| GET | /me | — | auth |
| GET | /me/export | — | auth. "Download my data": JSON file (attachment) with profile, addresses, cart, wishlist, orders, returns, reviews, stock alerts, store credits, newsletter status; no password hash, tokens or staff notes. 5/hour |
| PATCH | /me | name?, phone?, locale? (`en`/`km`), telegram_order_updates?, price_drop_alerts? (bool, off by default: email when a "Want to read" wishlist book's format drops 5% or more, at most one per book per 7 days, through the marketing outbox; offers don't count), cart_reminders? (bool, on by default: one email 24 h after books are left in the cart, max one a week and only after a cart change; `cart:remind` hourly, sent by the marketing outbox, cancelled if the customer came back, checked out or turned it off) | auth |
| POST | /cart-reminders/stop | customer, token (from the email link; turns cart reminders off) | public |
| POST | /cart-reminders/stop/one-click | ?customer=&token= (RFC 8058 List-Unsubscribe-Post) | public |
| GET | /me/sessions | — | auth. "Where you're signed in": one row per device (device from the browser, IP, signed in, last used, `is_current`). The demo account sees only its own session. |
| POST | /me/sessions/sign-out-others | — | auth, not demo. Signs out every other device; `signed_out` = count. |
| DELETE | /me/sessions/{id} | — | auth, not demo. Signs out one other device (404 if not yours/gone, 422 for this device: use /auth/logout). |
| PUT | /me/password | current_password (not needed if social-only), password, password_confirmation | auth, signs out other sessions, emails a security notice ("Your Bookly password was changed"). A **first** password (account without one): **New way in** (security review 2026-10-15): accounts with a password type it; accounts without one must have signed in within the last 10 minutes, else 403 `reason: sign_in_again` "For your safety, sign in again first, then try this within 10 minutes." |
| DELETE | /me | confirm=`DELETE`, password (or provider + access_token for social accounts; fresh sign-in within 10 min for passwordless accounts without verified email) | auth. Closes the account: refused (422) while an order is on its way or a return is open; signs out everywhere, removes reviews, wishlist and cart, hides the account. Accounts without a password or verified email (e.g. Telegram-only) require a fresh token (< 10 min old, else 403 `reason: sign_in_again`). `customers:erase-closed` (daily, and at most hourly from the staff customer list) erases name, email, phone, sign-in ids and addresses after `CLOSED_ACCOUNT_DAYS` (30); orders and returns are kept. |
| POST | /me/email | email, password (when the account has one), turnstile_token* | auth. Add or change the email: emails a 6-digit code to the **new** address (kept aside until confirmed). 422 when the password is wrong, the address is already yours, or another account (also a closed one) uses it. At most 5 codes an hour per account.. **New way in** (security review 2026-10-15): accounts with a password type it; accounts without one must have signed in within the last 10 minutes, else 403 `reason: sign_in_again` "For your safety, sign in again first, then try this within 10 minutes." |
| POST | /me/email/verify | code | auth. Saves the new address as verified, cancels codes sent to the old one, signs out other devices, and emails the old (proven) address "Your Bookly email was changed to n***@…". |
| POST | /me/connections/{google\|facebook} | access_token, password (when the account has one) | auth. Connects the provider: the token must be issued to our app (profile read from the provider); 409 if that provider account is linked to another Bookly account or another one is already connected; 422 if the token can't be verified (not 401: the customer stays signed in). A verified email gets a "was connected" notice.. **New way in** (security review 2026-10-15): accounts with a password type it; accounts without one must have signed in within the last 10 minutes, else 403 `reason: sign_in_again` "For your safety, sign in again first, then try this within 10 minutes." |
| DELETE | /me/connections/{google\|facebook} | — | auth. Disconnects it; 422 `reason: last_way_in` "Add a password first, so you can still sign in." when it's the only way left (`sign_in_methods` on the customer: `password` (with an email), `google`, `facebook`, `telegram` (a verified number, while the Telegram bot is on)). |
| GET | /me/store-credits | — | auth (customer). Store credits (refunds paid as a coupon), newest first, used and expired included: `{id, code, amount_usd, expires_at, used, expired, created_at}`. |
| GET | /me/stock-alerts | — | auth (customer). All stock alerts for the customer with book and variant details |
| POST | /me/stock-alerts | book_variant_id | auth (customer). 201. Physical, active format of public book currently out of stock. Max 50 active alerts per customer. |
| DELETE | /me/stock-alerts/{id} | — | auth (customer). 204. Removes an alert |

Token response shape: `{ "customer": {...}, "token": "...", "token_type": "Bearer", "expires_at": "ISO-8601" }`.
Customer `verified` = email **or** phone proven. Unverified customers can log in but shopping routes return 403 "Please verify your account first: enter the code we sent you." `email` is null for Facebook accounts that signed up without one. Sign-ups still unverified after `UNVERIFIED_CUSTOMER_HOURS` (48) are deleted by `customers:prune-unverified` (hourly where a scheduler runs; also at most hourly from sign-up and the staff customer list).

## Staff auth
| Method | Path | Body | Notes |
| --- | --- | --- | --- |
| POST | /staff/auth/login | email, password | 2FA on: `{two_factor_required: true, challenge_token}`. 2FA off: token + `two_factor_setup_required: true` |
| POST | /staff/auth/two-factor/challenge | challenge_token, code | returns token (up to 8 hours for staff, 4 for admins, 30 minutes idle). Challenge valid 5 min, single use. 5 wrong codes on the account (from any IP) = 429 for 15 min |
| POST | /staff/auth/activity | auth, empty body. Record workspace input. Returns 204. Rejects expired sessions with 401. Polls and ordinary API calls do not extend idle time. |
| POST | /staff/auth/two-factor/setup | — | auth; returns `secret` + `otpauth_uri` (render as QR) |
| POST | /staff/auth/two-factor/confirm | code | auth; enables 2FA |
| GET | /staff/auth/me | — | auth |
| POST | /staff/auth/logout | — | auth |
| POST | /staff/auth/forgot-password | email | always 200 |
| POST | /staff/auth/reset-password | email, code, password, password_confirmation | 2FA stays on |
| GET | /staff/sessions | — | auth; lists active sessions with device, IP, last_used_at, is_current |
| DELETE | /staff/sessions/{id} | — | auth; revokes specific session |
| POST | /staff/sessions/revoke-others | — | auth; revokes all other sessions except current |
| POST | /staff/sessions/revoke-all | — | auth; signs out everywhere (revokes all sessions) |
| GET | /staff/login-history | per_page? | auth; paginated login history (success, failed_password, failed_2fa, deactivated) |

Every staff feature route returns 403 `{two_factor_setup_required: true}` until 2FA is confirmed. Admin-only routes need an admin account.

## Rate limits
Every `/api` route: 120 requests per minute per logged-in user, otherwise per IP (`X-RateLimit-*` headers; 429 + `Retry-After`); Telegram's own webhook calls with the right `X-Telegram-Bot-Api-Secret-Token` are not limited. On top of that (owner, 2026-10-13): login/OTP/reset 5 per minute per email+IP and 30 per minute per IP; sending codes 3 per 10 minutes; **checkout** 5 per 5 minutes and 20 per hour per customer; checkout preview 30 per minute; **coupon check** 10 per minute per customer, and 5 codes that don't exist in a row lock it for 15 minutes (429, `Retry-After: 900`; a real but unusable code doesn't count, a right code resets the count); **`GET /books`** with `q` 60 per minute per IP, without `q` 120; **`POST /auth/telegram/status`** 60 per minute per IP and link (the website asks every 2 s); **dashboard** summary/sales 30 per minute per staff member; orders export 10 per minute; posting reviews 10 per minute. Email codes die after 5 wrong guesses; staff 2FA allows 5 wrong codes per account per 15 minutes.

## Public catalog (no login)
| Method | Path | Query / notes |
| --- | --- | --- |
| GET | /books | `q` (search as you type...; a top-level category's name also finds the books in its subcategories ("kids", "self help"), and a few shop words match what they mean as well as themselves: scifi/sci-fi → science fiction, children → kids, ya → young adult; when nothing matches it retries tolerating typos and the answer has `search.typo_tolerant: true`; when `AI_SEARCH_ENABLED=true` and `q` has 3+ words, semantic search embeds the query, finds up to 8 nearest books by meaning, and appends them after normal keyword results with `match: "meaning"`, rate limited to 30 AI searches/min per IP with 2s timeout), `ids` (comma-separated IDs or array, max 12; preserves order; drops missing/hidden), `category_id`, `author_id`, `series_id`, `publisher_id`, `format` (hardcover\|paperback\|ebook\|audiobook), `language`, `min_price`, `max_price`, `in_stock=1`, `sort` (relevance\|newest\|price_asc\|price_desc\|title\|rating; default relevance when `q`, else newest), `per_page` (20, max 100) |
| GET | /books/{id} | detail: description, page_count, categories, publisher, series {id,name,order}, active variants |
| GET | /books/{id}/related | "You may also like": `limit` (1-12, default 6) book cards, filled up to the limit in this order: 1) same series, the next books first (reading order), then the earlier ones; 2) similar books by meaning (when `AI_SIMILAR_ENABLED=true`: up to 6 nearest books by vector cosine distance <= 0.40, marked with `recommendation_reason: "similar"`); 3) bought together in >= 2 orders; 4) same category and same author (best sellers first); 5) same categories (best sellers first); 6) same authors (highest rated first); 7) store best sellers. Never the book itself, no duplicates, only visible books that can be bought (an active format in stock, or an ebook/audiobook). "Best sellers" and "bought together" count only orders that are not pending, cancelled, returned or deleted (processing and shipped count). The list (12 ids) is cached 1 hour per catalogue version; any staff change to a book (create, edit, delete, restore, authors, categories, series, bulk edit, CSV import) starts fresh lists for every book. Stock and visibility are re-checked on every read, so a sold-out or hidden book never shows (the list can then be shorter than `limit`).. Each card has `recommendation_reason` (2026-12-17): `series`, `similar` (AI), `also_bought`, `same_author`, `same_category` (incl. a new step after co-purchases: same language and ≥ 2 shared categories, most shared first) or `popular`. |
| GET | /books/{id}/also-bought | same as `/books/{id}/related` (kept for older clients) |
| GET | /catalog/recommendations | cart suggestions: `cart_ids`, `exclude_ids` (comma-separated), `limit` (1-12, default 6). Order: 1) for each series in the cart, the books after the furthest one in the cart, then the earlier ones (several series take turns, so the next book of each comes first); 2) same categories (best sellers first); 3) same authors (newest first); 4) store best sellers. No `cart_ids` = store best sellers. Never a cart or excluded book, no duplicates, buyable only. Not cached. |
| GET | /search/suggest | header search box suggestions (2026-12-17, throttle `suggest` 120/min per IP, cached 60 s): `q` (max 200). Returns `{data:{query, books (up to 5 book cards), authors [{id,name,books_count}] (up to 4, only with visible books), categories [{id,name,slug}] (4), series [{id,name}] (4), did_you_mean (string or null: only when no book or author matched; each misspelt word swapped for the nearest word in the typo-matched books), trending [string]}}`. Empty `q`: `trending` (≥ 3 counted searches in 30 days whose last search found books) and the 6 categories with most visible books. Not counted as a search. |
| GET | /authors | `q`, `per_page` — each with `books_count` |
| GET | /authors/{id} | author profile; books via `/books?author_id={id}` |
| GET | /categories | all categories (not paginated), with `books_count` |
| GET | /publishers | `q`, `per_page` |
| GET | /collections/live | Seasonal collections for the home page (owner 2026-11-01): up to 2 live ones (switched on, started, not ended, at least one visible book), by `position` then id; each `{id, slug, title_en, title_km, description_en, description_km, ends_at, books_count, books[]}` with up to 12 book cards in the admin's order. Hidden books are left out |
| GET | /collections/{slug} | One live collection with all its visible books (up to 60); 404 when hidden, scheduled, ended or empty |
| GET | /series | `per_page` |
| GET | /series/{id} | series with its books in reading order; for authenticated customers, includes `owned_count`, `in_cart_count`, and each book has `is_owned`, `is_in_cart` |
| GET | /books/{id}/next-volume | next volume in the series if this book belongs to a series; `null` if none |
| GET | /delivery/options | Public delivery policy: free delivery threshold, area base fees, and all 25 Cambodia provinces with fees, delivery days, and English/Khmer labels; `payment_methods` (`[{code: cod}, {code: khqr, mode: test\|bakong, pay_minutes}]`; KHQR only when enabled) |

Only books with at least one active variant are public. Book card fields: `id, title, language, publish_date, authors[{id,name}], cover_image_url, price_from_usd, price_from_khr, formats[], in_stock, rating_avg, review_count, offer`. `offer` is the best live automatic offer for that book (`{id, min_quantity, percent_off, amount_off, ends_at, target_label}`; `amount_off` is a fixed USD amount off for a fixed-amount offer, else null: biggest percent, tie -> lower `min_quantity`, then lower id) or `null`; it is on every book card (lists, detail, series page, wishlist). Live offers are cached 60 seconds, so a just-ended offer can show for up to a minute; checkout always re-checks. Variant fields: `id, format, isbn, price_usd, price_khr, in_stock, cover_image_url, release_date, allow_backorder, is_preorder, is_backorder` (exact stock is not public). `price_khr` is whole riel from the latest USD->KHR rate, `null` if no rate exists. Lists are paginated: `{data, links, meta}`.

## Staff catalog (staff token + 2FA; DELETE and restore are admin-only)

`GET /staff/search-insights?days=30` (`catalog:view`, 2026-12-17): `{data:{days, top:[{term,searches,last_results,last_searched_at}], no_results:[…]}}`, 20 rows each, `days` 1–90. Counted from page 1 of `GET /books?q=` (one count per IP hash per term per day; emails and phone numbers are never stored).

| Method | Path | Body |
| --- | --- | --- |
| GET | /staff/books | `q` (title, author name or ISBN), `status=draft\|scheduled\|live`, `category_id` (includes sub-shelves), `format`, `stock=in\|low\|out` (printed editions), `author_id`, `publisher_id`, `sort=newest\|title\|most_sold\|least_sold`, `trashed=1`, `per_page` — all books incl. not yet visible; `is_visible` flag |
| GET | /staff/books/{id} | also works for deleted books; includes `status` and `publish_at` |
| POST | /staff/books | title, description?, status? (admin only; staff always draft), publish_at? (admin only, required if scheduled), publisher_id?, series_id?, series_order?, language? (default English), page_count?, publish_date?, author_ids[]?, category_ids[]? |
| PATCH | /staff/books/{id} | any of the above; `status` and `publish_at` can only be changed by admin; editing live book as staff keeps it live |
| POST | /staff/books/bulk | ids (1-100), add_category_ids?, remove_category_ids?, status? (admin only), publish_at? (admin only) |
| POST | /staff/variants/bulk | ids (1-100), stock_quantity? (sets via adjustment), low_stock_threshold?, is_active?, price_usd? (admin only) |
| GET | /staff/books/export | admin only; UTF-8 CSV with BOM of all books and variants; formula injection protected (includes audience columns `age_min`, `age_max`, `school_grade`, `level`) |
| GET | /staff/books/export-template | admin only; sample CSV import template |
| POST | /staff/books/import/preview | admin only (throttle: 10/hour); multipart `file` (.csv ≤ 2 MB, ≤ 2000 rows, quoted cells may span lines); nothing is written. `data {preview_token, totals {total, new, update, error}, rows[{row_number, action, title, format, sku, messages[]}]}`. A row updates the format with the same SKU (any case), else ISBN; else creates a draft book + format (rows with the same title + authors share one book). **On an update a blank cell keeps the current value.** Optional audience fields: `age_min`, `age_max` (0–18, max ≥ min), `school_grade` (1–12), `level` (A1–C2). Categories must exist; authors/publisher/series are created; `publish_at` is shop time |
| POST | /staff/books/import/confirm | admin only (throttle: 10/hour); `preview_token` (single use, 30 min, same admin); checks every row again, then applies the valid ones in one transaction → `data {created, updated, skipped, errors[]}` |
| DELETE | /staff/books/{id} | admin; strict delete: `confirm` (title), `password`, `code` (2FA); soft delete into Trash with 30-day restore; Telegram alert |
| POST | /staff/books/{id}/restore | admin |
| GET | /staff/trash | admin; `type=books\|authors\|categories\|publishers\|series`, `page`, `per_page` — soft-deleted items with `deleted_at` and `days_until_purge` countdown |
| POST | /staff/trash/{type}/{id}/restore | admin; restores soft-deleted catalog entity and logs audit entry |
| POST | /staff/books/{id}/variants | format, sku, price_usd (max 2 decimals), isbn?, stock_quantity? (logged as restock), low_stock_threshold?, cover_image_url? (http/https only), is_active?, cost_price_usd? (admin only: supplier cost per copy, max 2 decimals, null clears; staff sending it get 422). Staff (not admin): price must be above $0 (422 "A price of $0, or a cut of more than half, needs an admin.") |
| PATCH | /staff/variants/{id} | any variant field; a stock change is logged as an adjustment. Staff (not admin): a new price of $0 or below half the current one is 422 (same message); admins can |
| POST | /staff/variants/{id}/restock | quantity (1-10000), supplier?, unit_cost_usd? (admin sees this, max 2 decimals), note? — physical formats only (ebook/audiobook 422). Inside a row lock: increases stock, sets the format's `cost_price_usd` to `unit_cost_usd` when one is given, logs movement and audit log |
| GET | /staff/variants/{id}/stock-history | newest first, paginated (20); id, created_at, change_qty, reason, reference (order/return), staff {id,name}, note, supplier, stock_after (running balance), unit_cost_usd (admin only) |
| GET | /staff/stock | physical variants overview with book title, format, sku, stock, threshold, status (`in_stock`\|`low`\|`out`); `status=low\|out`, `q` (title/SKU/ISBN), sorted by stock ascending by default, paginated |
| DELETE | /staff/variants/{id} | admin; 409 if ever ordered (set `is_active=false` instead) |
| POST / PATCH | /staff/authors, /staff/authors/{id} | name, bio?, photo_url? (http/https only) |
| POST / PATCH | /staff/categories, /staff/categories/{id} | name, slug? (auto from name) |
| POST / PATCH | /staff/publishers, /staff/publishers/{id} | name (unique) |
| POST / PATCH | /staff/series, /staff/series/{id} | name, description? |
| GET | /staff/series/{id} | series with ordered volumes and duplicate warnings |
| PUT | /staff/series/{id}/volumes | `{volumes: [{id, series_order}]}`: reorder volumes, returns duplicate warnings |
| DELETE | /staff/{authors\|categories\|publishers\|series}/{id} | admin; 409 while any book (incl. deleted) uses it; strict delete: `confirm` (name), `password`, `code` (2FA); soft delete into Trash |

Every staff create/update/delete is recorded in `admin_audit_logs` (who, action like `book_variant.updated`, changed fields before/after).

## Customer shopping (customer token + verified email)
| Method | Path | Body / notes |
| --- | --- | --- |
| GET | /addresses | default first |
| POST | /addresses | recipient_name, phone, address_line1, city, country, label?, address_line2?, state?, postal_code?, is_default?, latitude? + longitude? (optional map pin, both or neither, inside Cambodia; copied onto each order as shipping_address.latitude/longitude and shown to staff as a Google Maps link) — max 10; first one becomes default |
| PATCH | /addresses/{id} | any field; `is_default: true` moves the default (it cannot be switched off directly) |
| DELETE | /addresses/{id} | if it was the default, the newest remaining address becomes default |
| GET | /cart | see cart shape below |
| POST | /cart/items | book_variant_id, quantity? (default 1) — 201 + cart. Same format again = quantity increases |
| PATCH | /cart/items/{id} | quantity (1-10) |
| DELETE | /cart/items/{id} | returns the cart |
| DELETE | /cart | empties the cart |
| POST | /cart/coupon/check | code — preview only (10 per minute; 5 unknown codes in a row lock it 15 minutes); send the code again at checkout. A wrong, expired, inactive or too-small coupon gives the same 422 as before, even when an offer exists. 200: the old fields (`code, type, value, subtotal_usd, discount_usd/khr, total_before_shipping_usd/khr`) still describe **the coupon alone**. New: `applied` (`"coupon"` or `"offer"`: never both, the bigger discount wins, a tie goes to the offer), `offer` (the best live offer for the cart, same shape as the cart's `pricing.offer`, or null), `coupon_not_used` (`{code, reason: "offer_better"}` when the offer wins, else null), `best_discount_usd/khr`, `best_total_before_shipping_usd/khr` (the winner) and `free_shipping` (as the cart's, for the winner). Store credit is compared like any coupon |
| POST | /cart/series/{id} | "Complete the set": adds cheapest in-stock physical variant for every missing series volume not yet owned or in cart; returns `added`, `skipped`, and updated `cart` |
| GET | /wishlist | book cards, newest first, paginated |
| POST | /wishlist | book_id — 201 added, 200 already there |
| DELETE | /wishlist/{book_id} | 204 |

Cart rules: max 10 per line; physical formats need stock ("Only N left in stock."); ebooks/audiobooks are quantity 1 and need no stock.
Cart shape: `{data: {id, items: [{id, book_variant_id, book {id,title}, format, cover_image_url, quantity, unit_price_usd, unit_price_khr, line_total_usd, line_total_khr, issues: [{code, message, ...}], in_offer}], item_count, subtotal_usd, subtotal_khr, can_checkout, pricing}}`.
All cart endpoints (and the `cart` in reorder and data export) return this shape. The older fields keep their meaning: `subtotal_usd` and `line_total_usd` are before any discount.
`pricing` (automatic offers, spec `docs/superpowers/specs/2026-10-31-offers-design.md`; coupons are not included, they are compared in `POST /cart/coupon/check`):
- `subtotal_usd/khr`, `discount_usd/khr`, `total_before_shipping_usd/khr` (= subtotal - discount).
- `offer`: `{id, type: "buy_n_percent", min_quantity, percent_off, amount_off, ends_at, target_label, discount_usd, discount_khr}` or null. The live offer that saves the most (tie -> lower id). Once the covered books reach `min_quantity`, every covered book gets `percent_off` % off, rounded down to the cent per line; ebooks and audiobooks count; lines with a blocking issue never count. `target_label` = the series or category name when the offer has exactly one such target, else null.
- `nudge`: `{offer_id, add_quantity, percent_off, target_label}` or null. At most one: an offer the cart has at least 1 covered book for but fewer than needed; when an offer already applies, only one with a higher percent. Fewest extra books first, then higher percent, then lower id.
- `free_shipping`: `{threshold_usd/khr, amount_needed_usd/khr, is_free}` or null (null when `FREE_SHIPPING_THRESHOLD` is empty or 0, or the cart has only ebooks/audiobooks). Judged on subtotal minus discount, the same rule as checkout.
- Each item's `in_offer` is true when `pricing.offer` discounts that line.
Example (the 2 Sherlock Holmes books at $10 + a cookbook at $30, offer "buy 2 Holmes, 15%"): `discount_usd` "3.00", `total_before_shipping_usd` "47.00", `free_shipping.amount_needed_usd` "3.00", `in_offer` true, true, false.
Issue codes: `unavailable`, `out_of_stock`, `insufficient_stock` (+ `available_quantity`) block checkout; `price_changed` (+ `previous_price_usd`) is information only. `subtotal_usd` counts only lines without blocking issues.
Coupon check response: `{data: {code, type, value, subtotal_usd, discount_usd, discount_khr, total_before_shipping_usd, total_before_shipping_khr}}`; errors are 422 on `code` (invalid, inactive, not started, expired, usage limit, minimum subtotal, already used by you).

## Staff coupons (staff token + 2FA; DELETE admin-only)
| Method | Path | Body |
| --- | --- | --- |
| GET | /staff/coupons | `q`, `active=0/1`, `per_page` |
| GET | /staff/coupons/{id} | |
| POST | /staff/coupons | **admin** (owner 2026-10-15). code (stored uppercase), type (percentage\|fixed), value (percentage max 100), min_order_amount?, max_uses?, starts_at?, expires_at?, is_active? |
| PATCH | /staff/coupons/{id} | **admin**. any of the above (`used_count` is read-only) |
| DELETE | /staff/coupons/{id} | 409 once used — set `is_active=false` instead |
| GET | /staff/collections | Seasonal collections, `q` (title), `per_page`. Each: all fields, `status` (`live`, `scheduled`, `ended`, `hidden`), `books[{id, title, in_trash}]` in order |
| GET | /staff/collections/{id} | |
| POST | /staff/collections | **admin**. `title_en` (1-120), `slug`? (made from `title_en`; lowercase words joined by `-`; unique; `live` is reserved), `title_km`?, `description_en`/`description_km`? (max 300), `starts_at`?, `ends_at`? (after starts_at), `is_active`? (default **false**), `position`? (home order), `books`? (ordered book ids, max 60, each existing and not in the trash). Audited |
| PATCH | /staff/collections/{id} | **admin**. any of the above; `books` replaces the ordered list when sent. No audit row when nothing changed |
| DELETE | /staff/collections/{id} | **admin**. Its book list goes with it. Audited |
| GET | /staff/offers | Automatic offers. `q` (name), `status` (`live`, `scheduled`, `paused`, `ended`, `used_up`, `no_books`), `per_page`. Each offer: all columns, `status`, `targets[{type, id, label, in_trash}]`, `orders_count` |
| GET | /staff/offers/{id} | |
| POST | /staff/offers | **admin** (owner 2026-10-31). name (1-100, internal), applies_to (`all`\|`selected`), min_quantity (2-20), percent_off (0.01-50), starts_at?, ends_at? (after starts_at), max_orders?, is_active?, targets (`selected` only: 1-200 of `{type: book\|category\|series, id}`, duplicates saved once, each must exist and not be in the trash). Audited; clears the live-offers cache so the shop sees it at once |
| PATCH | /staff/offers/{id} | **admin**. any of the above; `is_active=false` pauses. `targets` replaces the list when sent; `applies_to=all` drops the targets; `selected` needs targets. `used_count` is read-only. A PATCH that changes nothing writes no audit row |
| DELETE | /staff/offers/{id} | **admin**. 409 once used: pause it instead |

## Checkout and orders (customer token + verified email)
| Method | Path | Body / notes |
| --- | --- | --- |
| POST | /checkout/preview | coupon_code?, address_id?, delivery_note? — totals for the current cart: `{subtotal, discount, shipping_fee, tax, total}` each `{usd, khr}`, plus `coupon_code`, `requires_shipping`, `delivery_area`, `can_checkout`, `is_free_shipping`, `free_shipping_threshold`, `amount_needed_for_free_shipping`, `province_code`, `province_name`, `estimated_delivery`. Nothing is saved. **Offer vs coupon:** `discount` and `total` are the amounts the customer really pays, i.e. with **the winner** (offer or coupon, never both; bigger discount wins; tie -> offer); free-delivery fields and `shipping_fee` are judged on subtotal minus that discount. `coupon_code` is set **only when the coupon won**. New: `applied` (`"offer"`, `"coupon"` or null), `offer` (the best live offer for the cart, won or not, same shape as the cart's `pricing.offer`, or null), `coupon_not_used` (`{code, reason: "offer_better"}` or null). A bad coupon still gives 422 on `coupon_code`. Preview and checkout use one totals function (`CheckoutService::totals`), so they cannot differ |
| POST | /checkout | Header `Idempotency-Key: <8-100 chars, A-Z a-z 0-9 - _>` (required, new value per order). Body: address_id, payment_method (`cod`, or `khqr` when enabled: the order waits for payment, see `/orders/{id}/payment`; "order placed" messages are sent when it is paid), coupon_code?, delivery_note? (max 300), offer_id? — 201 + order. Same key again: 200 + the same order and header `Idempotent-Replayed: true` (the coupon and offer uses are not counted again). The discount is the winner of offer vs coupon (same function as the preview). `offer_id` = the offer the customer saw in the preview: if it no longer applies (ended, paused, used up, cart changed) the answer is 422 on `offer_id` ("This offer has just ended…") and nothing is placed; without it, the order gets whatever wins at that moment |
| GET | /orders | `status`, `per_page` — newest first |
| GET | /orders/{id} | includes `status_history`. Every order has `source`: `website` or `telegram` (placed in the Bookly bot); the staff order endpoints show it too. Line `title`/`format` (and the documents' `sku`, `isbn`, `authors`) are what the book was when ordered, not today's book |
| POST | /orders/{id}/cancel | reason? — only while `pending` |
| GET | /orders/{id}/payment | KHQR orders only (404 otherwise). `{status: awaiting_payment\|paid\|expired\|cancelled, mode: test\|bakong, expires_at, seconds_left, total_usd, paid?, qrs[{currency, amount, qr, md5}]}`. Bakong polling checks at most every 10 seconds before expiry. After expiry, an inconclusive check keeps the order pending with zero seconds and no QR codes. After three inconclusive checks at least five minutes apart, staff receive a khqr_review alert. Verify against the bank before confirming or cancelling. 60/min (own counter, so polling never blocks the buttons). Design: `docs/superpowers/specs/2026-11-02-khqr-payments-design.md` |
| POST | /orders/{id}/payment/qr | `{currency: USD\|KHR}`: that QR (made on first ask; the KHR amount is whole riel at that moment's rate and does not change). 10/min |
| POST | /orders/{id}/payment/simulate | Test mode only (404 in bakong mode): pays the waiting QR with no real money. 10/min |
| POST | /orders/{id}/reorder | "Buy again": adds every item (same quantity) to the cart with the normal cart rules; when fewer copies are in stock it adds what is left; returns `added` (`quantity` added, `requested_quantity`, `note` when fewer were added, else null), `skipped` (with `reason`, e.g. out of stock) and the new `cart`; 10/min |
| GET | /orders/{id}/invoice | print data for the customer's own invoice (same shape as `/staff/orders/documents`); 422 for a cancelled order; 30/min |

Checkout rules: always today's price; shipping fee by the address's province and area when any hardcover/paperback is in the order (Phnom Penh `SHIPPING_FEE_PHNOM_PENH`, default 1.50 USD; provinces `SHIPPING_FEE_PROVINCES`, default 3.00 USD, with per-province rate overrides in `shop.shipping_fees.province_rates`), 0 if all digital. When physical subtotal (after coupon discount) reaches `FREE_SHIPPING_THRESHOLD` (default 50.00 USD), shipping is free ($0.00). `POST /checkout/preview` takes an optional `address_id` (else the default address) and returns `delivery_area`, `province_code`, `province_name`, `is_free_shipping`, `free_shipping_threshold`, `amount_needed_for_free_shipping`, and `estimated_delivery`; tax 0; stock is deducted when the order is placed and put back on cancel; the cart is emptied and a confirmation email is queued. Errors (422): `cart` (empty, or items unavailable / not enough stock — reload `GET /cart` to see which), `address_id`, `payment_method`, `coupon_code`, `delivery_note`, `idempotency_key`.

Order shape: `{id, order_number (ORD-YYYYMMDD-XXXXX), status, payment_method, payment_status, placed_at, item_count, items[{id, book_variant_id, book_id, title, format, quantity, unit_price_usd, subtotal_usd, discount_usd}], subtotal_usd, discount_usd, shipping_fee_usd, tax_usd, total_usd, total_khr, coupon_code, offer, shipping_address{...}, can_cancel, delivery_note, is_free_shipping, estimated_delivery, status_history[{status, note, created_at}]}`.
- `offer`: `{id, name, min_quantity, percent_off}` copied when the order was placed, or null. `id` becomes null if the offer is later deleted; the rest stays.
- Item `discount_usd`: this line's share of the order discount. Offer: each covered line's own discount, other lines 0.00. Coupon: split by line price, the rounding cents on the last line. The lines always add up to `discount_usd`. Orders placed before this change show 0.00 on every line.
- Cancelling an order gives the coupon use and the offer use back (the offer count never goes below 0).

Status flow: `pending -> processing -> shipped -> delivered`; `cancelled` only from pending (customer or staff) or processing (staff). Cash on delivery: payment `pending` at checkout, `succeeded` when delivered, `failed` when cancelled.

## Staff orders and notifications (staff token + 2FA)
| Method | Path | Body / notes |
| --- | --- | --- |
| GET | /staff/orders | `status`, `payment_method` (cod\|khqr), `q` (order number, customer email or name), `from`, `to` (dates), `per_page` |
| POST | /staff/orders/bulk-status | `ids[]` (1–50, distinct), `status` (processing\|shipped\|delivered; cancel stays one order at a time: 422), `note?` (≤ 500, added to every timeline). Each order changes on its own through the same rules as `/staff/orders/{id}/status` (stock, payment, history, audit, customer email); returns `{status, updated[{id, order_number, status}], failed[{id, order_number, reason}]}` in the order asked (unknown id: "Order not found."). 20/min |
| GET | /staff/orders/documents | `ids[]` (1–50, distinct): print data for invoices and packing slips, in the order asked, unknown ids left out. Per order: `customer`, `shipping_address`, `items[{title, authors[], format, is_digital, sku, isbn, quantity, unit_price_usd, subtotal_usd}]`, totals, `coupon_code`, `refunded_usd` (refunded returns), `amount_to_collect_usd` (an unpaid cash-on-delivery order: the total; else 0.00), `delivered_at`, `delivery_note`, `khr {rate, rate_effective_at, total, amount_to_collect}` at the rate in force when the order was placed (null if none was set then). 30/min |
| GET | /staff/orders/{id} | adds `customer {id,name,email,phone}`, `staff_note`, history with `changed_by`, `allowed_next_statuses` |
| POST | /staff/orders/{id}/mark-paid | Order managers supply `note` (3-500, required) and `payment_id` (required for multiple pending QRs, match the bank currency and amount). A KHQR order waiting for payment becomes `paid` (e.g. money seen in the bank app); audit log. Staff orders list `payments[{provider, status, amount, currency, reference, paid_at, how: bakong\|test\|staff, paid_after_cancel, additional_payment}]` |
| POST | /staff/orders/{id}/status | status (processing\|shipped\|delivered\|cancelled), note? — 422 for a move the flow does not allow |
| PATCH | /staff/orders/{id}/staff-note | `staff_note` (nullable, max 1000) — private staff note; audited (order.updated); 30/min |
| GET | /staff/notifications | `unread=1`, `per_page` — in-app alerts; `meta.unread_count` |
| POST | /staff/notifications/{id}/read | |
| POST | /staff/notifications/read-all | |

Low-stock alert (`type: low_stock`) is sent to every staff member once, when a sale takes a format to or below its `low_stock_threshold`: `data {book_variant_id, book_id, title, format, sku, stock_quantity, low_stock_threshold, message}`.

## Returns (customer token + verified email)
| Method | Path | Body / notes |
| --- | --- | --- |
| GET | /orders/{id}/returnable-items | `{order_id, returnable_until, can_request_return, reason_unavailable, items[{order_item_id, title, format, purchased_quantity, returnable_quantity}]}` |
| POST | /orders/{id}/returns | reason, items[{order_item_id, quantity, reason?}] — 201 + return |
| GET | /returns | own returns, newest first |
| GET | /returns/{id} | |
| DELETE | /returns/{id} | withdraw; only while `requested` |

Rules: order must be `delivered`; within `RETURN_WINDOW_DAYS` (default 3) of delivery; physical formats only (ebooks/audiobooks are not returnable); some or all copies, never more than bought minus copies already in requested/approved/refunded returns; one requested/approved return per order at a time. Errors (422): `order` (not delivered, window closed, request in progress, nothing left), `items`.
Return shape: `{id, order_id, order_number, status (requested|approved|rejected|refunded), reason, items[{id, order_item_id, title, format, quantity, unit_price_usd, reason}], refund_amount_usd, is_refund_final, staff_note, requested_at, resolved_at, can_withdraw}`. Before the refund `refund_amount_usd` is an estimate: the items minus their share of the order's discount (shipping is not refunded). Orders with a discount per line (offer or coupon, placed after the offers change): each returned book gives back its price minus its **own** line discount share, so a book that had no offer discount is refunded in full, and books kept keep their discount even when they fall under the offer's minimum (no claw-back); rounding favours the customer by at most 1 cent per line. Older orders (all lines 0.00): a share of the whole-order discount, as before. Refund record: `refund_method` (cash\|bank_transfer\|store_credit, null for older refunds), `refund_reference`, `refunded_at`, `store_credit {code, amount_usd, expires_at}`; staff also get `refunded_by {id, name}`.

## Staff returns (staff token + 2FA)
| Method | Path | Body / notes |
| --- | --- | --- |
| GET | /staff/returns | `status`, `q` (order number, customer email or name), `per_page` — adds `customer`, `handled_by` |
| GET | /staff/returns/{id} | |
| POST | /staff/returns/{id}/approve | note? — requested -> approved (no stock change yet) |
| POST | /staff/returns/{id}/reject | note (required) — requested or approved -> rejected |
| POST | /staff/returns/{id}/refund | `method` (required: `cash`\|`bank_transfer`\|`store_credit`), `reference?` (≤ 100, only for bank_transfer), `note?` — approved -> refunded: books back in stock, refund record saved (amount, method, reference, who, when). `store_credit` makes a one-use fixed coupon `CREDIT-XXXXXXXX` for the refund amount, locked to this customer (anyone else gets the unknown-code answer), valid until 23:59:59 shop time on the same day 12 months later; the customer email says how they were refunded |

When every physical copy of an order has been refunded, the order becomes `returned` and its payment `refunded`.

## Reviews
| Method | Path | Auth | Body / notes |
| --- | --- | --- | --- |
| GET | /books/{id}/reviews | public | `sort` (newest\|highest\|lowest), `rating` (1-5), `per_page` (10, max 50). `meta.rating_summary {average, count, distribution {5,4,3,2,1}}` |
| POST | /books/{id}/reviews | customer, verified | rating (1-5), comment? — 403 unless the book (any format) is in one of your delivered orders, 409 if already reviewed |
| GET | /reviews | customer, verified | your reviews, incl. hidden ones (`is_visible`) |
| PATCH | /reviews/{id} | customer, verified | rating?, comment? |
| DELETE | /reviews/{id} | customer, verified | |
| GET | /staff/reviews | staff | `visible`, `book_id`, `max_rating`, `q` (comment text) |
| POST | /staff/reviews/{id}/hide | staff | note? — removes it from the public list and the book's average |
| POST | /staff/reviews/{id}/show | staff | note? |

Public review shape: `{id, book_id, rating, comment, reviewer_name ("Sok D."), verified_purchase, created_at, updated_at}`.

## Admin (admin token + 2FA unless noted)
Deactivated staff and customers get 403 "This account has been deactivated. Please contact support." when logging in (after a correct password).

### Staff members
| Method | Path | Body / notes |
| --- | --- | --- |
| GET | /staff/members | `q` (name/email), `role` (admin\|staff), `active`, `per_page` — `{id, name, email, role, permissions, two_factor_enabled, is_active, created_at, updated_at}` |
| POST | /staff/members | name, email, role, permissions? — emails a 6-digit setup code valid 72 h; the new member calls `POST /staff/auth/reset-password {email, code, password, password_confirmation}`, then logs in and sets up 2FA |
| PATCH | /staff/members/{id} | name?, role?, permissions? — a role or permission change signs the member out everywhere |
| GET | /staff/members/{id}/login-history | `per_page` — admin only; paginated login history for member |
| POST | /staff/members/{id}/deactivate | signs them out, blocks login |
| POST | /staff/members/{id}/activate | |
| POST | /staff/members/{id}/reset-two-factor | lost phone: 2FA off, signed out; they set it up again at next login |
| POST | /staff/members/{id}/resend-invitation | new 72 h setup code (3 per 10 min) |

Rules (422 on `staff`): you cannot change your own role, deactivate or reset yourself; the last active admin can never be demoted or deactivated.

### Customers
| Method | Path | Auth | Body / notes |
| --- | --- | --- | --- |
| GET | /staff/customers | staff | `q` (name/email/phone), `tag` (tag name filter), `active`, `verified`, `closed`, `per_page` — includes `tags`, `orders_count`, `login_methods`, `removal_at` (unfinished sign-ups: when they're deleted), `closed_at` / `erase_at` (closed accounts); `closed=1` lists accounts closed in the last 30 days, newest first; `meta.counts {verified, unverified, closed}` for the tabs |
| GET | /staff/customers/{id} | staff | adds `tags`, `stats {orders_by_status, returns_count, reviews_count, lifetime_spent_usd (admin only), last_order_at}` and `recent_orders` (5, with `total_usd` visible to admins only) |
| GET | /staff/customers/{id}/notes | staff | lists staff notes on customer (author name + timestamp) |
| POST | /staff/customers/{id}/notes | staff | adds staff note on customer (`body` 1–2000 chars); audit-logged |
| DELETE | /staff/customer-notes/{id} | staff | deletes note (author or admin only); audit-logged |
| PUT | /staff/customers/{id}/tags | staff | `{tags: string[]}` (max 10 tags, 1–40 chars, inner spaces collapsed, case-insensitive match reuses existing tag spelling); audit-logged |
| GET | /staff/customer-tags | staff | `q` suggestions (name + customer count, only tags in use, top 20) |
| POST | /staff/customers/{id}/resend-verification | staff | resends verification email to unverified customer; limit 3 per hour per customer; audit-logged |
| POST | /staff/customers/{id}/reopen | admin | Reopens an account the customer closed, within its 30 days (422 if open or past 30 days). Audit `customer.reopened`; emails the customer; reviews, wishlist and cart removed at closing aren't restored. The detail endpoint also returns closed accounts. |
| POST | /staff/customers/{id}/close | admin | Closes a customer account: `{password, code, confirm}`. Admin password, current 2FA TOTP code, and customer's email (or phone) typed exactly. Revokes tokens, removes reviews/wishlist/cart, soft-deletes customer (30-day restore window). 422 if open orders/returns, invalid password/code, wrong confirmation. The confirmation and open orders/returns are checked before the password and code, so a typo doesn't use up the one-time code. Audit `customer.closed`; OpsAlert to owner chat only. Throttle 5/min. |
| POST | /staff/customers/{id}/deactivate | admin | signs them out, blocks login |
| POST | /staff/customers/{id}/activate | admin | |
| DELETE | /staff/customers/{id} | admin | deletes an unfinished sign-up now (frees its email); 422 for verified customers or anything with orders, returns, reviews or addresses; audit-logged |

### Exchange rates and audit log
| Method | Path | Body / notes |
| --- | --- | --- |
| GET | /staff/exchange-rates | USD->KHR history with `is_current`; `meta.current_rate` |
| POST | /staff/exchange-rates | rate (> 0, up to 6 decimals), effective_at? (default now; a future date schedules the change) |
| GET | /staff/audit-logs | `staff_user_id`, `action` (e.g. `book_variant.updated`), `entity_type`, `entity_id`, `from`, `to`, `per_page` (50) — `{id, staff {id,name,email}, action, entity_type, entity_id, before, after, created_at}`; `meta.entity_types` lists filter values |

### Dashboard
Query for both: `period` = today \| 7d \| 30d (default) \| 90d \| 12m \| custom with `from` and `to` (YYYY-MM-DD, max 366 days); summary also `compare` (boolean, default true). The 12-month period ends today and starts 12 calendar months before tomorrow. Days follow `SHOP_TIMEZONE` (default Asia/Phnom_Penh). Revenue is cash basis: an order counts on the day it was delivered, a refund on the day it was paid back (shipping is never refunded). Admin only.

`GET /staff/dashboard/purchases` returns active physical variants at or below their low-stock threshold and variants in active waiting orders, sorted by book and format. Each row includes current net stock, waiting quantity and `quantity_to_buy = max(0, threshold + 1 - stock)`. The target is one above the alert threshold so the variant is no longer low-stock. Checkout already deducts reservations, so adding waiting quantity again would overstate purchases. Use `?format=csv` for a spreadsheet-safe export. Admin only.

Dashboard summary includes `books_sold` and `ebooks_sold` copies in non-cancelled orders placed during the period, plus the same counts and percentage changes for the preceding period. Daily insights include both counts and previous-period counts. These copy counts use order item format snapshots when available, with the variant format as a fallback; they are not cash-basis revenue.

Insights include `payment_methods` (non-cancelled placed order totals, counts and share of those totals; not cash received), `promotions.gift_orders`, and `cart_reminder_recovery`. Recovery measures sent reminders whose full seven-day window has elapsed and whose still-identifiable customer placed a non-cancelled order within seven days. Each reminder is counted separately; recent reminders are excluded until the observation window ends. These are associations, not proof an email caused a purchase.

Insights also include current `attention` counts for pending orders, open returns, low-stock formats, waiting orders, reviews created in the last seven days, and open/pending chats. `activity` contains the ten newest staff audit events with action and entity identifiers only, without before/after data. Both are admin-only and share the insights cache.

`delivery_areas` counts non-cancelled placed orders separately for Phnom Penh, recognized provinces and unknown locations. Unknown addresses are not guessed to be a province for analytics.
| Method | Path | Returns |
| --- | --- | --- |
| GET | /staff/dashboard/summary | `period`, `revenue {gross_usd, refunds_usd, net_usd, gross_khr, refunds_khr, net_khr}`, `delivered_orders`, `average_order_value_usd`, `average_order_value_khr`, `orders_placed`, `orders_by_status`, `new_customers` (verified sign-ups in the period), `best_sellers[{book_id, title, copies_sold, sales_usd, sales_khr}]` (top 10), `top_categories[{category_id, name, copies_sold, sales_usd, sales_khr}]` (top 5; a book in two categories counts in both), `open_returns`, `low_stock[{book_variant_id, book_id, title, format, sku, stock_quantity, low_stock_threshold}]`, and unless `compare=0`: `comparison {period, revenue, delivered_orders, average_order_value_usd, average_order_value_khr, orders_placed, new_customers, change_percent {gross_revenue, refunds, net_revenue, delivered_orders, average_order_value, orders_placed, new_customers}}` for the period of the same length just before. `change_percent` has 2 decimals; when the previous value is 0 it is 100.0 if there is something now, else 0.0. `*_khr` amounts are whole riel at the current rate, null while no USD→KHR rate is set. |
| GET | /staff/dashboard/sales | one row per day: `{date, orders_placed, gross_revenue_usd, refunds_usd, net_revenue_usd, net_revenue_khr}` (days without sales are 0) |
| GET | /staff/dashboard/insights | **admin**, same `period`/`from`/`to`. `trend[]` (per day: `net_revenue_usd`, `orders_placed`, `average_order_usd`, `new_customers`, each with a `previous_*` twin for the same day index of the previous period, plus `previous_date`); `dead_stock` (`days` 60, `variants`, `copies`, `value_usd/khr`, `items[]` top 10 by value with `last_sold_at` or null: printed, in stock, no copy in a non-cancelled order in 60 days); `stock_value` (`copies`, `value_usd/khr`, `basis: selling_price`: no cost price exists); `top_authors[]` (top 10 by copies in orders placed); `provinces[]` (top 10 by orders placed; `code`, `name`, `name_km`, `orders`, `total_usd/khr`; "Unknown" when the address has no known province); `promotions` (`orders`, `offer_orders`, `offer_discount_usd`, `coupon_orders`, `coupon_discount_usd`, `plain_orders`); `repeat_customer_rate` (`customers`, `returning`, `percent`). Cancelled/deleted orders never count; 5-minute cache |
| GET | /staff/dashboard/counts | **all staff**. Menu badges: `pending_orders`, `open_returns` (requested + approved), `low_stock` (printed formats at or below their threshold). 60-second cache |

Revenue is cash basis: an order counts on the day it was delivered (cash on delivery is collected then); a refund counts on the day it was refunded.

### Orders export
| Method | Path | Notes |
| --- | --- | --- |
| GET | /staff/orders/export | `from`, `to` (YYYY-MM-DD, required, max 366 days, `SHOP_TIMEZONE` days, by `placed_at`). Downloads `orders-<from>-to-<to>.csv` (UTF-8 with BOM for Excel). Columns: order_number, placed_at, status, customer_name, customer_email, items, subtotal_usd, discount_usd, shipping_fee_usd, tax_usd, total_usd, coupon_code, payment_method, payment_status, shipping_city, shipping_country, offer_name (last, added with offers; empty when no offer). Text starting with `= + - @` is prefixed with `'` so spreadsheets do not run it as a formula. 10 per minute. |

### System health (admin only)
| Method | Path | Returns |
| --- | --- | --- |
| GET | /staff/health | `{status: ok\|degraded\|down, checks: {database, queue {pending, failed, oldest_pending_seconds}, telegram_bot {status: off\|ok\|degraded, error?}, payments {mode: test\|bakong, status, token_expires_at, last_check_at}}}`. Database down returns HTTP 503; otherwise 200. Overall `degraded` when a queued job has waited over 10 minutes or the Telegram bot is degraded, or (bakong mode) Bakong refuses us or the token is missing/expired/invalid; `token_expiring` (≤ 7 days) is a warning only. The token is never shown. Bot `off` without a token; `getWebhookInfo` cached 10 minutes. Bot `ok` when its URL matches this request's webhook address and no delivery error is dated within the last 30 minutes. Auto-repairs webhook if needed. Accessible by admin staff only. |

### Reports (admin only, throttle `admin-analytics` 30/min)
Cached for 5 minutes per report and range. All endpoints take `from` and `to` (YYYY-MM-DD, required, max 366 days, in `SHOP_TIMEZONE`, default Asia/Phnom_Penh) and optional `format=json|csv` (CSV streamed with UTF-8 BOM `\xEF\xBB\xBF` and formula injection prevention).

**Revenue & Accounting Definitions (consistent with Dashboard):**
- **Cash basis:** Gross revenue = orders delivered in the period (by `order_status_history.status = delivered` timestamp).
- **Refunds:** Returns marked refunded in the period (by `returns.resolved_at`). Shipping fees are kept and never refunded.
- **Net revenue:** Gross revenue minus refunds.
- **Cancelled orders:** Excluded from revenue, best sellers, top categories, and coupons. Counted in orders breakdown and cancellation rate.
- **USD -> KHR:** Converted with the current exchange rate, like the dashboard (invoices and receipts use the rate at the order date instead). `null` when no rate is set.
- **Previous period comparison:** Period of equal length immediately preceding `[$start - days, $start)`. Change percent is 2 decimals; when previous value is 0, it is 100.0 if current > 0, else 0.0.

| Method | Path | Query params | Returns / Notes |
| --- | --- | --- | --- |
| GET | /staff/reports/sales | `from`, `to`, `group` (day\|week\|month, default day), `format` (json\|csv) | Totals in USD & KHR (gross revenue, refunds, net revenue, delivered orders count, orders placed, average order value, items sold, discounts, shipping fees), previous period comparison with `%` change, and series per day/week/month (empty intervals filled with 0s). |
| GET | /staff/reports/orders | `from`, `to`, `format` (json\|csv) | Total orders placed in range, breakdown by order status, cancellation rate (`%`), average delivery time from order placed to delivered (hours), breakdown by payment method (`cod`, `card`, `khqr`), and delivery area (`phnom_penh` vs `provinces`, the checkout rule `DeliveryArea`), plus previous period comparison. |
| GET | /staff/reports/products | `from`, `to`, `limit` (default 10), `format` (json\|csv) | Best sellers by units sold and by revenue (book ID, variant ID, title, format, units, revenue in USD & KHR), worst sellers with stock > 0, low-stock list (`stock_quantity <= low_stock_threshold`), and revenue by category. |
| GET | /staff/reports/customers | `from`, `to`, `format` (json\|csv) | Total new verified customers in range, daily new verified customers series, returning customer rate (`customers with >= 2 orders in range / customers with an order in range * 100`), and top 10 customers by total spend in range (name, email, orders count, total spent in USD & KHR). |
| GET | /staff/reports/funnel | `from`, `to`, `format` (json\|csv) | 4 measurable steps from database: Carts with items -> Orders placed -> Orders delivered -> Orders returned. "Carts with items" = carts that still hold items added in the range + orders placed in the range (a cart is emptied at checkout), so it is an estimate; there is no visit tracking. Each step includes count, conversion rate from first step (`%`), conversion rate from previous step (`%`), and drop-off rate (`%`). |
| GET | /staff/reports/coupons | `from`, `to`, `format` (json\|csv) | Coupon performance (code, type, value, times used in range, total discounts given, total order revenue) and refunds breakdown (total count, amount in USD & KHR, and breakdown by refund reason). |
| GET | /staff/reports/offers | `from`, `to`, `format` (json\|csv) | **admin**. What each automatic offer sold: per offer (current name, or the order's copy; the rule `min_quantity`/`percent_off` the orders were sold with) `orders`, `units` (all books in those orders), `units_with_offer` (books on discounted lines), `revenue` (order totals), `discount`, `average_order`, `books_per_order`; plus `without_offer` with the same numbers for orders that had no offer. Orders placed in the range, not cancelled, not deleted, shop time zone, 5-minute cache. CSV: one row per offer + "Orders without an offer". |
| GET | /staff/reports/profit | `from`, `to`, `group` (day\|week\|month), `format` (json\|csv) | **admin**. Profit: `restock_spend` (restocks made in the range, copies × `unit_cost_usd`; restocks without a cost counted in `restock_units_without_cost`), `sales` (book lines of orders delivered in the range after line discounts, no delivery fees), `cost_of_goods` (weighted average restock cost of each format up to the end of the range × copies; ebooks/audiobooks cost 0), `gross_profit`, `margin_percent`, `profit_after_refunds` (gross profit − refunds paid in the range + cost of the returned copies). Profit only uses books with a known cost; the rest is `sales_cost_unknown` and `cost_unknown[]`. Also `comparison` (same length before), `series`, `by_supplier`, `by_category`, `top_books` (top 10 by profit). 5-minute cache. CSV: one row per bucket + totals. |
| GET | /staff/reports/inventory | `days` (7\|14\|30\|60\|90, default 30), `format` (json\|csv) | **admin**. Inventory health today (printed active formats): stock value at cost (weighted average restock cost) and at selling price, `potential_profit`, low/out-of-stock counts, `runs_out` (top 20 that run out within 30 days at the sales speed of the last `days` days, with `suggested_buy` for 30 days), `not_selling` (in stock, no order for 90 days, top 20 by value), `by_category`. 5-minute cache. `GET /staff/dashboard/purchases` rows now also have `sold_last_30_days` and `days_left`. |
| GET | /staff/reports/export | `from`, `to` | **admin**, 10/min. Every report in one Excel file (.xlsx): Summary, Sales by day, Top books, Top customers (names and emails), Orders, Coupons and refunds, Offers. Money as numbers with $/៛ formats; text never becomes a formula. Built with OpenSpout in a temp file, deleted after sending. |

### Newsletter
| Method | Path | Auth | Body / notes |
| --- | --- | --- | --- |
| POST | /newsletter/subscribe | public | `email`, `locale`? (en\|km), `turnstile_token`? — 202 "Check your inbox to confirm." (always same message, no enumeration). Double opt-in confirmation email throttled to at most once per 10 minutes per email. Rate limit 5/hour per IP. |
| POST | /newsletter/confirm | public | `token` — confirms subscription (sets confirmed_at, clears confirm_token_hash). A confirm link works for 7 days. |
| POST | /newsletter/unsubscribe | public | `token` — unsubscribes from newsletter via web form. |
| POST | /newsletter/unsubscribe/one-click | public | query `token` (RFC 8058 one-click unsubscribe for mail user agents). Every newsletter email includes `List-Unsubscribe` + `List-Unsubscribe-Post: List-Unsubscribe=One-Click` headers. |
| GET | /me/newsletter | customer | `{subscribed, status, locale}` |
| PUT | /me/newsletter | customer, verified | `subscribed` (bool), `locale`? (en\|km) — verified customer can subscribe or unsubscribe without confirmation email. 403 if unverified. |
| GET | /staff/newsletter/summary | admin | `{confirmed, pending, unsubscribed, total, daily_limit}` (daily_limit = MARKETING_DAILY_LIMIT) |
| GET | /staff/newsletter/campaigns | admin | paginated list of campaigns: `status` (draft\|sending\|sent: `sent` once its last email went out), `recipients_total`, `sent_count` |
| POST | /staff/newsletter/campaigns | admin | `subject_en`, `subject_km`?, `body_en`, `body_km`?, `book_ids`? (up to 12). Creates draft campaign; audit-logged. |
| GET | /staff/newsletter/campaigns/{id} | admin | campaign details with chosen book previews |
| PUT | /staff/newsletter/campaigns/{id} | admin | update draft campaign (422 if not draft); audit-logged. |
| DELETE | /staff/newsletter/campaigns/{id} | admin | delete draft campaign (422 if not draft); audit-logged. |
| POST | /staff/newsletter/campaigns/{id}/test | admin | sends test newsletter email to authenticated admin's own email address directly; audit-logged. |
| POST | /staff/newsletter/campaigns/{id}/send | admin | queues campaign rows to `marketing_outbox` for all confirmed subscribers in their locale (fallback to English if Khmer empty); transitions status to `sending` -> `sent`. Returns estimated days to complete at `MARKETING_DAILY_LIMIT` (60/day). Cannot be sent twice. Audit-logged. |



### Category tree and catalog filters (roadmap v3 phase 1, 2026-11-05)

- Categories have `parent_id` (two levels), `sort_order`, `icon`. A starter tree of 12 top-level categories (Fiction,
  Khmer books, Khmer school books, English learning, Self-help & growth, Business & money, Non-fiction, Comics & manga,
  Kids, Young adult, Education & reference, Arts & hobbies) with ~65 children is installed by a migration; existing
  categories are kept (same slug = reused and placed under its parent; others stay top-level).
- `GET /categories?tree=1`: menu tree with `children` and `total_books`; empty categories left out.
- Staff: POST/PATCH `/staff/categories` take parent_id (must be top-level; a category with children stays top-level),
  sort_order, icon; DELETE refuses (409) while it has sub-categories.
- Books: `age_min`, `age_max` (0-18), `school_grade` (1-12), `level` (A1-C2), all optional, on cards and staff edit.
- Books: `reader_rating` (1.0-5.0, one decimal) with `reader_rating_source` (≤ 60 chars, required with the rating), optional, on cards, detail and staff edit. A public score staff enter with its source (e.g. 4.3, Goodreads); the storefront shows it, labelled, until the book has customer reviews. `sort=rating` ranks by the customer average, falling back to `reader_rating`.
- Book CSV import/export: `GET /staff/books/csv/export` and `POST /staff/books/csv/import` include audience columns `age_min`, `age_max`, `school_grade`, `level`, with relational consistency validation (`age_max >= age_min`) and CEFR level normalization.
- Sample catalog seeder: `php artisan db:seed --class=SampleCatalogSeeder` populates 120+ curated titles across all 12 starter categories with realistic pricing, stock, audience metadata, and ~34% ebook availability.
- Customer addresses: `POST/PATCH /me/addresses` accept optional `latitude` and `longitude` for delivery map pin positioning.
- Cart reminders: Customer opt-in flag `cart_reminders` on `PATCH /me`, with signed one-click unsubscribe links in reminder emails.
- Leaked-password protection: Passwords checked during registration and password resets against HIBP Pwned Passwords API using k-Anonymity (SHA-1 prefix).
- `GET /books`: category_id now includes sub-categories; new `category_ids[]`, `formats[]`, `age`, `school_grade`,
  `level`, `has_ebook`, `facets=1`; sorts `best_selling` (copies in non-cancelled orders, last 90 days) and `most_reviewed`.

### Ebooks (roadmap v3 phase 2, 2026-11-06)

Ebooks are read in the browser only: the API never sends the file, only page images with the reader's email and order
number burned in. Staff upload a PDF per book (`POST /staff/books/{book}/ebook`, max 50 MB); `ebooks:render` (every
minute via MaintenanceTasks) turns it into page images 15 pages at a time with poppler. A customer owns an ebook through
an order with its ebook format in status paid/processing/shipped/delivered. Pages need header `X-Reader-Device`
(random id kept by the browser; max 3 devices, one self-removal per 30 days, staff reset). Free preview: first 10%
(staff can change it), no account. Files live on `EBOOK_DISK` (private; `r2_private` in production).
Endpoints: `GET /me/ebooks`, `GET|DELETE /me/ebook-devices[/{id}]`, `GET /reader/{book}`, `GET /reader/{book}/pages/{n}`,
`PUT /reader/{book}/progress`, `GET /reader/{book}/preview`, `GET /reader/{book}/preview/pages/{n}`,
staff `GET|POST|PATCH|DELETE /staff/books/{book}/ebook`, `POST /staff/customers/{customer}/ebook-devices/reset`.
# Human support chat (Phase 7)

All paths below are relative to `/api/v1`. Customer routes require a verified customer token and scope every lookup to its owner (foreign orders/conversations return 404). Staff routes require a 2FA staff token with `support:manage` or `admin`. Demo accounts cannot use authenticated support writes.

| Method | Path | Behaviour |
| --- | --- | --- |
| POST | `/support/guest` | Name (100), email (255), plain message (2000), `turnstile_token`; Turnstile when configured, 3 requests/hour/IP. Creates a conversation and emails confirmation; returns only `{data:{id}}`, never a public read token. |
Customer support chat needs a signed-in customer token but **not** a verified email (owner 2026-11-17: unverified customers could only use the guest form, whose replies go by email only).

| GET / POST | `/support/conversations` | Paginated owned conversations / start with `topic`, optional owned `order_id`, `message`. |
| GET | `/support/conversations/{conversation}` | Latest 100 public messages in chronological order; `before_id` retrieves the preceding page. |
| POST | `/support/conversations/{conversation}/messages` | Plain `message`, max 2000 characters; closed chats reject messages. Customer `is_internal` cannot create notes. |
| POST | `/support/conversations/{conversation}/read` | Mark incoming public messages read; refresh presence. |
| POST | `/support/conversations/{conversation}/status` | Customer can send only `status:closed`. |
| POST | `/support/conversations/{conversation}/rating` | Closed owned conversation, once only; `stars` 1–5, optional plain `comment` max 500. |
| GET | `/staff/support/conversations` | Paginated inbox; `status`, `topic`, `assigned_to_me=1`, `unread=1`. |
| GET | `/staff/support/conversations/{conversation}` | Staff detail includes internal notes and customer/guest contact, optional order reference; `before_id` paging. |
| POST | `/staff/support/conversations/{conversation}/messages` | Reply or `is_internal:true` staff note; notes never appear in customer responses, Telegram or emails. |
| POST | `/staff/support/conversations/{conversation}/read` | Mark customer messages read. |
| POST | `/staff/support/conversations/{conversation}/status` | `open`, `pending`, `closed`; staff can reopen. |
| POST | `/staff/support/conversations/{conversation}/assign` | `staff_id` active eligible staff, or null to unassign. |
| GET | `/staff/support/staff` | Eligible active staff IDs/names, no credentials or Telegram IDs. |
| GET / POST | `/staff/support/quick-replies` | List/create plain templates: `title`, `body_en`, `body_km`. |
| PATCH / DELETE | `/staff/support/quick-replies/{reply}` | Edit/delete template; changes audited. |
| POST | `/staff/support/telegram-users` | Admin only: `staff_id`, nullable positive `telegram_user_id`; explicitly authorises that linked active staff sender. |

Topics: `order`, `payment`, `ebook`, `delivery`, `other`. Reply status is `pending` after staff reply, `open` after customer reply. No automated replies or typing simulation. Authenticated writes are limited to 20/minute per principal; read receipts have no message quota. Plain text rejects HTML delimiters; rendering escapes text and never auto-links URLs. All state changes lock the same conversation row; duplicate ratings and Telegram retries cannot create duplicates.

Lists/details return private, no-cache `ETag`; `If-None-Match` returns 304 when unchanged. CORS exposes ETag. Poll detail every 5 seconds while mounted, background customer lists every 30 seconds; staff inbox uses the existing 30-second admin refresh and focus refresh, paused during editing. A 304 detail response skips loading message history. Presence refreshes at most every 30 seconds; visible messages are marked read explicitly.

Away customer notification email and guest reply email are limited to once/30 minutes/conversation. Guest emails include the actual public staff replies; further replies are batched by `support:send-emails` through existing web maintenance. Active customer presence suppresses immediate email; unread replies are emailed after leaving. Internal notes never cause outbound delivery. Email/provider failures log a generic event and numeric reference only. An email delivery failure consumes its cooldown slot; provider-level retries are not added.

Telegram uses the existing Bookly bot, webhook secret and `OPS_STAFF_CHAT_ID`. Alerts contain only reference/topic/admin link. Only replies to stored alert message IDs in that group from explicitly linked active eligible staff are accepted; update IDs deduplicate retries. Existing private phone sign-in remains intact. Human setup is described in README; no webhook/settings changes are made by this task.

Daily `support:anonymise` replaces message bodies and clears contact/order/staff references and rating comments on conversations closed for more than one year; reopen resets the retention clock. Both support maintenance commands are registered in `MaintenanceTasks` for free-plan web requests. Anonymised conversations cannot reopen. No public chat or rating endpoint exists.
# Local assistants

`POST /assistant` accepts a plain `question` (300 characters). A verified customer's bearer token enables only their own order answers; unauthenticated requests can use general help and catalogue search. Replies contain `intent`, plain `text`, optional internal `link`, up to five public book cards, and `handoff`. Unknown questions are redacted of email addresses and phone numbers before aggregation. It uses no external model or network call. Both guest IPs and authenticated principals are limited to 20 questions/minute.

Since 2026-12-17 every answer also has `context` (the book filters used, or null), `suggestions` (up to 4 follow-up questions in the request language, each understood by the assistant) and `notice` (null, or why the books differ from the question). Send the previous `context` back as `context` with the next question: a follow-up made only of refinement words ("cheaper ones", "under $5", "in Khmer", "ebooks only", "best sellers", "newest") changes that search instead of starting a new one. "Cheaper" with no price means 70% of the last price limit, or under $10. The context is cleaned on every request (known keys, scalar values, `max_price` 0–100000, `q` 200 characters). New intents: `author` ("books by Jane Austen", "ស្នាដៃ …", links `/authors/{id}`) and `similar` ("books like The Hobbit", "ដូច …": the book's related books, links `/books/{id}`). A short question with no other cue ("dune", "hary poter") is tried as a title search before the `unknown` answer; request words ("about", "i want", "can you show me") are not searched for. "cheap"/"cheapest" sorts by price, "top rated" by rating, "for a 10 year old"/"age 12"/"អាយុ ៨ ឆ្នាំ" sets `age` (0–18), and a gift or "something to read" shows the best sellers (context keys `age`, sorts `price_asc` and `rating`). New intent `book`: "who wrote Dune", "how much is The Hobbit", "is Dune in stock" answer that fact about the best title match (typo tolerant), with the book and a link to `/books/{id}`; no match falls through to the other rules. A book search that finds nothing retries with typo tolerance (`notice` says so), then drops the text and keeps the other filters (or shows best sellers). Since 2026-12-18 follow-ups can point back: `book` and `similar` answers return `context.book_id`, and "who wrote it", "is it in stock", "how much is this book", "tell me more", "books like this" and "more by this author" use that book (only a visible book; otherwise, or with no earlier book, intent `clarify` asks which book). "Show more"/"more"/"next" ("បន្ថែមទៀត") gives the next five books of the same search (`filters.page`, 1–20; the "Show more" chip is offered only when there are more); any other refinement goes back to page 1. New intents `cancel_order` ("cancel my order": how to cancel, link `/account/orders`) and `handoff` ("talk to a human", "customer service": `handoff` true, nothing logged as unanswered). "Are ebooks available" lists ebooks and "is the shop open" gives the opening hours.

`POST /staff/assistant` requires a two-factor staff token; each topic additionally checks the permission for the underlying data. `/staff/assistant/faqs` and `/staff/assistant/unanswered` require `support:manage` or admin. FAQs accept bilingual question/answer, keywords and active state; staff can create, update or delete them, or supply an `unanswered_id` when creating one. Template text is excluded from audit snapshots. Run `php artisan db:seed --class=AssistantFaqSeeder` deliberately when initial FAQs are desired; it is not run on deployment.

## Wallet and referrals (Phase 10)

Gift cards were removed on 2026-11-17 (tables dropped by `2026_11_18_000001_remove_gift_cards_and_gift_note`).

Referrals ship off: `REFERRALS_ENABLED=false`. `GET /shop/features` reports availability (`referrals`), and `telegram_bot` gives the bot's @username for "Shop on Telegram" links (null when the bot is off). Feature routes return 404 while disabled, including unauthenticated calls; customer navigation hides them. Admin pages explain manual enablement. Only Danish changes hosting settings.



Checkout preview/place accept optional `use_credit`. Preview returns `credit_balance`, `credit_used`, `payment_due`, and `referral_discount`; order/document resources add `credit_used_usd` and `payment_due_usd`. The full order total remains the sale value; external payment is only the remainder. A fully funded order is paid with no fabricated external receipt. Cancellation restores credit once. Returns add `credit_refund_usd` and `external_refund_usd`: cumulative proportional allocation restores prepaid value to its wallet and only refunds the external share via the existing cash/bank/coupon flow. Existing one-use return coupons stay compatible.

Email-verified non-demo customers use `GET /me/referrals` for their code and paged status history (no friend personal data). Registration accepts optional `referral_code` and `referral_device`; attribution is new-account only. Browser attribution lasts 30 days. The first order receives the configured $2 discount when net merchandise after the winning offer/coupon is at least $10; this referral discount combines with that ordinary winner and is allocated over remaining line values for returns. An ineligible first order consumes eligibility; later orders cannot claim it. Shipping thresholds use the final discounted merchandise amount.

`referrals:reward` runs hourly through MaintenanceTasks. The configured $2 sharer reward is journalled once after delivery +7 days without any return request/cancellation. Same email, normalized phone, saved delivery address or hashed signup device rejects the reward, checked again before awarding. Device identifiers are an additional abuse signal, not proof of unique humans. Profile locking enforces 10 rewards per shop-calendar month, including subsequently voided rewards. Cancel/refund/admin void recovers available reward credit once. Already-spent reward amounts are recorded as `unrecovered_cents` for staff review; balances never become negative and no hidden future charge is created.

Admin-only `GET /staff/referrals` (status filter) and `POST /staff/referrals/{id}/void`. Staff actions are audited without codes. Paid card cancellation requires a manual refund; the API never pretends to transfer money back. Gift funding is a liability and is not included as book-sale revenue; order sale value is recognized through the existing delivery reporting.


When checkout uses credit, also send the preview's `expected_payment_due_usd` as a decimal string. A changed due amount returns 422 on `use_credit`; no order, debit or inventory change is committed. Refresh the wallet balance before retrying. Split-tender payment analysis allocates each order's amount between wallet and its external method, so mixed orders can appear in two method counts while amount shares still add to 100%.

Fully credit-funded orders follow the existing paid-order cancellation policy: no extra customer cancellation entitlement is created, including for ebooks. Existing waiting-stock exceptions and authorized staff cancellations still apply; the wallet allocation is restored when cancellation is permitted.

### Checkout delivery contact and Phnom Penh estimate (2026-11-14)
- `POST /checkout` accepts optional `delivery_phone` (string, max 30, phone characters). It overrides the order shipping phone only; saved addresses are unchanged. Omitted values retain the saved address phone for older clients.
- Phnom Penh estimates span the order date through the next calendar day in Asia/Phnom_Penh, including evenings and weekends (days_min=0, days_max=1). Provincial working-day calculations remain unchanged.

### Activity search and administration (2026-11-16)
`GET /staff/audit-logs` keeps the original `source=audit` default. `source=all` combines the existing staff audit, inventory movement and order status history ledgers; `source=inventory` / `source=orders` isolate them. No historical events are copied or backfilled. Row identity is `(source,id)`.
Filters: `q` (literal substring, max 200), `staff_user_id`, `actor=staff|system`, exact `action`, `entity_type`, `entity_id`, `from`, `to`, `page`, `per_page` (1–100). Dates include complete shop-calendar days, converted to UTC. Metadata supplies global action/entity/actor choices for the selected source, plus source capabilities and shop timezone. Current SKU/title context is joined for format records and returned separately as `context`; before/after snapshots remain unchanged. Search also matches that catalogue context. Inventory `sale` means stock allocated, not payment received; order history covers orders without physical stock movements. Unrecorded past activity is not invented.
`GET /staff/newsletter/campaigns` additionally accepts `q` (English/Khmer subject substring, max 200) and `status=draft|sending|sent`, before pagination. Both endpoints retain their existing admin authorization.


## Suppliers (Phase 3, 2026-11-16)
| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | /staff/suppliers | `q` (name, contact, phone), `active` (0\|1), `type` (publisher\|distributor) | `catalog:view`. Active first, by name. Each: `id, name, type, publisher {id,name}\|null, contact_name, phone, email, note, is_active, restocks, units, spend_usd, last_restock_at`. |
| POST | /staff/suppliers | `name` (required, unique ignoring case), `type` (publisher\|distributor, default distributor), `publisher_id` (publisher type only, one supplier per publisher), `contact_name`, `phone`, `email`, `note`, `is_active` | `catalog:manage`. Audited. 201. |
| PATCH | /staff/suppliers/{id} | same, all optional | `catalog:manage`. Audited. Suppliers are never deleted; `is_active=false` switches one off. |
| POST | /staff/variants/{id}/restock | new optional `supplier_id` (an active supplier) | The supplier's name is also written to `supplier`, so history and the profit report read the same. |


## Store settings, goal and book sales (Phase 4, 2026-11-16)
| Method | Path | Body / query | Notes |
|---|---|---|---|
| GET | /staff/settings/shop | – | `catalog:view`. `shipping_fee_phnom_penh_usd`, `shipping_fee_provinces_usd`, `free_shipping_threshold_usd` (null = off), `monthly_sales_goal_usd` (null = none), `province_rates` (read-only, config). |
| PATCH | /staff/settings/shop | any of the four `*_usd` fields | **admin**. Fees 0–100; threshold/goal null or 0 = off. Checkout (`DeliveryArea::fee`, `freeShippingThreshold`) and the assistant use the saved values; config/shop.php is the fallback. Audited `shop_settings.updated`. |
| GET | /staff/dashboard/goal | – | **admin**. This calendar month (shop time zone), cash basis: `net_revenue_usd`, `goal_usd`, `percent`, `expected_by_today_usd`, `on_track`, `needed_per_day_usd`, `days_passed`, `days_in_month`. |
| GET | /staff/books/{id}/sales | – | `catalog:view`. `sold_30_days`, `sold_90_days`, `sales_90_days_usd`, `sold_all_time`, `rank_90_days` (null if no sale), `books_ranked`, `last_sold_at`, `by_format`. |

`GET /staff/reports/products` adds `top_authors` (copies in orders placed). `GET /staff/reports/customers` adds `customers_ordered`, `first_time_customers` (first ever order in the range), `returning_customers` (had ordered before), `average_spend_usd/khr`, and comparison `customers_ordered`, `average_spend_usd`, change `customers_ordered`, `average_spend`.
