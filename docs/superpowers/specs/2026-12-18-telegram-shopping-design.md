# Telegram shopping — design (2026-12-18)

## Intent
Customers in Cambodia live in Telegram. Let them find and buy **physical books** inside the existing Bookly bot,
without opening the website. Concept approved by the owner from the mockup
(search → cart & delivery → pay & track; physical books only; ebooks link to the website).

## Goals
- Browse in the bot: free-text questions and searches answered by the shop helper (`RulesEngine`), best sellers,
  new arrivals, "More like this", "Show more". Each book is one photo message (cover, title, author, price, stock)
  with buttons.
- Cart in the bot: add, +/−, remove; same cart as the website.
- Checkout in the bot: choose a saved address, see delivery fee and total, pay by cash on delivery or Bakong KHQR
  (QR image sent in the chat, "I've paid" check). Orders are marked `source = telegram`.
- My orders: the last orders with status and a website link.
- English and Khmer (customer's saved language, else Telegram's `language_code`).

## Non-goals
- Ebooks and audiobooks in the bot (book cards show physical formats only; ebook questions get a website link).
- Creating accounts or adding addresses in the bot (website links instead).
- Coupons, store credit and KHR QR in the bot (website only). Group chats.

## Anti-goals (a failure even if it "works")
- A second checkout path with different rules: the bot must call the same `CartService`, `CheckoutService`
  and `KhqrPaymentService` as the website.
- A Telegram retry (same update) placing two orders, or anyone but the linked account's owner placing an order.
- Breaking the existing bot flows (website sign-in, phone confirm, order updates, support replies from the staff group).

## Constraints
- Same webhook (`POST /telegram/webhook`, secret header). Existing flows keep priority: support group replies,
  contacts for a pending link, "/start <code>", the sign-in/sign-out buttons.
- No queue worker on the free host: outgoing calls are made in the webhook request, at most a few per update.
- New migrations only (no edits to existing ones). Human-style branch and commit messages.

## Approaches considered
1. **Bot as another client of the existing services (chosen).** A `TelegramShop` service routes messages and
   button taps (`callback_query`) to cart/checkout/payment services and sends replies with the Bot API.
   Trade-off: more outgoing calls per update, but one source of truth for prices, stock and rules.
2. Telegram Mini App (web page inside Telegram). Nicer UI, but it is a second frontend to build and host,
   and it is not a chat flow (the approved concept is a chat).
3. Bot that only links to website pages. Cheapest, but not "shopping in Telegram".

## Decisions
- **Who can buy:** a chat is linked when a customer has `telegram_chat_id` = this chat. An unlinked chat can browse;
  cart/checkout/orders ask to connect with Telegram's "share my phone number" (Telegram proves the number; only a
  verified phone of an active account matches; the owner gets a security email). No account → link to sign up.
- **Physical only:** a card's price/stock come from the cheapest active paperback/hardcover variant; books with
  only digital variants are skipped. If the cart holds digital items, checkout stops and offers "Remove ebooks" or
  the website.
- **State:** per chat in cache (`telegram-shop:{chat}`), 24 h: the helper's `context`, the last list for "Show more",
  the chosen address. Button data is short codes (`add:<variant>`, `inc:<item>`, `pay:cod:<address>` …, ≤ 64 bytes).
- **Retries:** each `update_id` is handled once (cache add). Checkout uses an idempotency key from the chat and the
  tapped message, so a repeated tap returns the same order.
- **KHQR:** USD QR only, rendered to PNG on the server (bacon/bacon-qr-code with GD, already in the image) and
  uploaded with `sendPhoto`. "I've paid" runs the same payment check as the website.
- **Order updates:** a Telegram order turns on Telegram order updates for that customer (they are shopping in this
  chat); the existing "order placed" message is the confirmation.
- **Allowed updates:** the webhook registration adds `callback_query`.

## Left to the builder
Exact wording (en/km), message layout, number of cards per page (3), and how many saved addresses to list (5).
