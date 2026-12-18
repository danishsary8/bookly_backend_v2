# Telegram Shopping Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Customers find, cart, and buy physical books (cash on delivery or KHQR) inside the existing Bookly Telegram bot.

**Architecture:** A new `App\Services\Telegram\Shop` namespace. `TelegramShop` is the router the webhook calls for any private message or button tap that the existing flows do not handle. It talks to the existing `RulesEngine`, `CartService`, `CheckoutService` and `KhqrPaymentService`, and sends replies through `TelegramBot::call` (plus a new multipart `upload`). Per-chat state lives in cache.

**Tech Stack:** Laravel 13, PHPUnit with `Http::fake` for the Bot API, PostgreSQL, bacon/bacon-qr-code (GD renderer).

**Spec:** `docs/superpowers/specs/2026-12-18-telegram-shopping-design.md`

## Global Constraints
- Branches: `feature/telegram-shopping` in bookly_backend_v2 and bookly_frontend. Human-style commit messages with no tool names; never merge.
- New migrations only; do not edit the 27 existing ones.
- Existing bot behaviour unchanged: `TelegramBotTest`, `TelegramSignUpTest`, `TelegramOrderUpdatesTest`, `SupportChatTest`, `TelegramHealthTest` stay green.
- Bot API calls go to `config('services.telegram_bot.url').'/bot'.token.'/'.method`. Tests use `Http::preventStrayRequests()` and fake `api.telegram.org/*`.
- Physical formats = `paperback`, `hardcover`. Digital = `ebook`, `audiobook`.
- Button `callback_data` ≤ 64 bytes.
- Every customer-facing sentence in `lang/en/telegram_shop.php` and `lang/km/telegram_shop.php`.
- Log every finished step in `docs/WORKLOG.md`. Pint clean. Full suite green before each push.

## Review Focus
1. Telegram re-sending the same update (same `update_id`, or the same "Pay" tap twice) must not place two orders or add twice. Covered in Tasks 1 and 5.
2. A chat that is not linked, or linked to a deactivated customer, must never see or change a cart or place an order. Covered in Task 3.
3. Books with only ebook/audiobook variants, and ebook lines already in the cart, must never be sold through the bot. Covered in Tasks 2 and 5.
4. The existing flows must keep working: "/start <code>", contact sharing for a pending link, the sign-in/sign-out buttons, support replies in the staff group. Covered in Tasks 1 and 3.
5. Bot API failures (timeouts, refused photo URL) must not 500 the webhook, or Telegram retries forever. Covered in Task 1, with a photo→text fallback in Task 2.

---

## Phase 1 — Foundation and browsing

### Task 1: Router, menu, state, retries

**Files:**
- Create: `app/Services/Telegram/Shop/TelegramShop.php` (router), `app/Services/Telegram/Shop/ShopChat.php` (state + send helpers), `lang/en/telegram_shop.php`, `lang/km/telegram_shop.php`
- Modify: `app/Http/Controllers/Api/V1/TelegramWebhookController.php`, `app/Services/Telegram/TelegramBot.php` (`allowed_updates` += `callback_query`)
- Test: `tests/Feature/Telegram/TelegramShopTestCase.php` (shared helpers), `tests/Feature/Telegram/ShopMenuTest.php`

**Interfaces:**
- Produces:
  - `TelegramShop::handleMessage(array $message, int $updateId): bool` and `TelegramShop::handleCallback(array $callback, int $updateId): void`.
  - `ShopChat::for(int $chatId, ?string $languageCode): ShopChat`, with:
    - `send(string $text, ?array $markup = null): void`
    - `photo(string $url, string $caption, ?array $markup): void` (falls back to text when Telegram refuses the photo)
    - `upload(string $pngBytes, string $caption, ?array $markup): void`
    - `answer(string $callbackId, ?string $toast = null): void`
    - `get(string $key, mixed $default = null)`, `put(string $key, mixed $value): void`
    - `customer(): ?Customer` (active, linked by `telegram_chat_id`)
    - `locale(): string`
  - Test helpers: `message(string $text, int $updateId)`, `tap(string $data, int $updateId)`, `sent(): Collection` (Bot API requests made).
- Webhook order:
  1. Support group reply.
  2. Callback query → shop.
  3. Contact (existing flow, else shop connect in Task 3).
  4. "No, it wasn't me" / "Sign me out everywhere" / "/start <code>".
  5. Anything else private → shop.

- [ ] Step 1: Write `ShopMenuTest`:
  - `test_start_without_code_shows_the_shop_menu`: `/start` sends a message with a reply keyboard holding the six menu buttons (en labels from the lang file).
  - `test_khmer_telegram_users_get_the_khmer_menu`: `from.language_code=km` gives the km labels.
  - `test_the_same_update_is_handled_once`: posting update 41 twice gives one `sendMessage`.
  - `test_button_taps_are_acknowledged`: a callback query gets an `answerCallbackQuery`.
  - `test_a_failing_bot_api_still_answers_204`: Telegram 500 → webhook 204, no exception.
  - `test_existing_start_code_flow_is_untouched`: `/start <code>` for an order-updates link still answers as before.
  - `test_webhook_registration_asks_for_button_taps`: `allowed_updates` = `['message', 'callback_query']`.
- [ ] Step 2: Run `php artisan test --filter=ShopMenuTest`. Expected: FAIL (class/route behaviour missing).
- [ ] Step 3: Implement.
  - Dedupe with `Cache::add('telegram-update:'.$updateId, 1, 1 day)` in the shop only, because the existing tests reuse update_id 1.
  - Sends are wrapped in try/catch of `TelegramBotProblem`, logged without the token.
  - The webhook returns `noContent()` after the shop handles a message.
- [ ] Step 4: Run `php artisan test --filter='ShopMenuTest|TelegramBotTest|TelegramSignUpTest|TelegramOrderUpdatesTest|SupportChatTest|TelegramHealthTest'`. Expected: PASS.
- [ ] Step 5: Commit "Let the Telegram bot open a shop menu and handle button taps".

### Task 2: Book cards, helper answers, show more, more like this

**Files:**
- Create: `app/Services/Telegram/Shop/BookCards.php`
- Modify: `TelegramShop.php`, lang files
- Test: `tests/Feature/Telegram/ShopBrowseTest.php`

**Interfaces:**
- Consumes: `ShopChat` (Task 1), `RulesEngine::answer(string, ?Customer, array $context): array` with keys `intent`, `text`, `books`, `context`, `suggestions`, `handoff`, `link`.
- Produces:
  - `BookCards::physical(array $bookCards): array<int, array{book: array, variant: BookVariant}>`: the cheapest active physical variant per book, in-stock first; digital-only books are dropped.
  - `BookCards::send(ShopChat $chat, array $cards): void`: one photo per book, buttons `add:<variantId>` and `like:<bookId>`.
- Behaviour:
  - Free text and the menu buttons "Best sellers" / "New arrivals" go to `RulesEngine::answer` with the chat's saved context.
  - The bot sends `text`, then at most 3 physical cards. Answer `suggestions` become buttons `ask:<n>`; the texts are stored in state.
  - "Show more" uses the helper's page refinement, the same as "show more" typed.
  - `like:<bookId>` → `RecommendationService::getRecommendedIdsForBook`, then physical cards.
  - The "Search books" button replies with a prompt.
  - Ebook words (intent `ebook`, or a question naming ebook/audiobook) → `telegram_shop.ebooks_on_website` with a URL button to `{shop.url}/books?has_ebook=1`.
  - Intent `handoff` → URL button to `{shop.url}/contact`.

- [ ] Step 1: Write `ShopBrowseTest`:
  - `test_a_search_sends_one_photo_card_per_physical_book`: caption has title, author, `$` price, stock; buttons `add:<paperback variant id>`, `like:<id>`.
  - `test_ebook_only_books_are_not_shown`.
  - `test_the_cheapest_in_stock_physical_variant_is_offered`.
  - `test_a_card_without_cover_is_sent_as_text`.
  - `test_a_refused_photo_falls_back_to_text`: sendPhoto 400 → sendMessage.
  - `test_follow_ups_use_the_chat_context`: "who wrote dune", then "who wrote it", names Frank Herbert.
  - `test_suggestion_buttons_ask_that_question`.
  - `test_more_like_this_sends_related_books`.
  - `test_ebook_questions_point_to_the_website`.
  - `test_km_chat_gets_khmer_answers`.
- [ ] Step 2: Run `php artisan test --filter=ShopBrowseTest`. Expected: FAIL.
- [ ] Step 3: Implement. Load variants with one query: `BookVariant::whereIn('book_id', ids)->where('is_active', true)->whereIn('format', physical)`.
- [ ] Step 4: Run `php artisan test --filter='ShopBrowseTest|ShopMenuTest|Assistant'`. Expected: PASS.
- [ ] Step 5: Commit "Show book cards and helper answers in the Telegram shop".

## Phase 2 — Account link and cart

### Task 3: Connect a Bookly account from the bot

**Files:**
- Create: `app/Services/Telegram/Shop/ConnectAccount.php`
- Modify: `TelegramWebhookController.php` (contact with no pending link → shop), `TelegramShop.php`, lang files
- Test: `tests/Feature/Telegram/ShopConnectTest.php`

**Interfaces:**
- Produces:
  - `ConnectAccount::ask(ShopChat $chat): void`: a reply keyboard with a `request_contact` button; sets state `connect=1`.
  - `ConnectAccount::shared(ShopChat $chat, int $fromId, array $contact): void`.
  - `TelegramShop::requireCustomer(ShopChat): ?Customer`: asks to connect and returns null when the chat is not linked.

- [ ] Step 1: Write `ShopConnectTest`:
  - `test_cart_actions_ask_an_unlinked_chat_to_connect`.
  - `test_sharing_a_verified_number_links_the_chat`: sets `telegram_chat_id` and sends `AccountSecurityNotice` (Notification fake).
  - `test_someone_elses_contact_is_refused`: `contact.user_id != from.id`.
  - `test_an_unknown_number_gets_the_sign_up_link`.
  - `test_a_deactivated_account_cannot_connect_or_shop`.
  - `test_a_contact_without_asking_first_keeps_the_old_expired_answer`.
  - `test_a_pending_website_link_still_wins_over_the_shop`.
- [ ] Step 2: Run `php artisan test --filter=ShopConnectTest`. Expected: FAIL.
- [ ] Step 3: Implement. Match `Customer::where('phone_e164', normalized)->whereNotNull('phone_verified_at')`, reusing `PhoneNumber::normalize`.
- [ ] Step 4: Run `php artisan test --filter='ShopConnectTest|TelegramBotTest|TelegramSignUpTest'`. Expected: PASS.
- [ ] Step 5: Commit "Let shoppers connect their Bookly account in Telegram".

### Task 4: Cart in the bot

**Files:**
- Create: `app/Services/Telegram/Shop/CartView.php`
- Modify: `TelegramShop.php`, lang files
- Test: `tests/Feature/Telegram/ShopCartTest.php`

**Interfaces:**
- Consumes: `CartService::add/setQuantity/remove/summary`.
- Produces:
  - `CartView::show(ShopChat $chat, Customer $c, ?int $editMessageId = null): void`, with:
    - The lines (title, format, quantity, line total), subtotal, and a note per digital line.
    - Buttons `dec:<item>`, `inc:<item>`, `rm:<item>`, `checkout`.
    - Edits the message in place when `editMessageId` is given.
  - Callbacks: `add:<variant>` (toast "Added", plus a "🛒 My cart" button), `inc`, `dec` (removes at 1), `rm`, and the "My cart" menu button.

- [ ] Step 1: Write `ShopCartTest`:
  - `test_add_puts_the_variant_in_the_website_cart`.
  - `test_cart_shows_lines_and_subtotal`.
  - `test_plus_minus_and_remove_edit_the_cart_message`: `editMessageText`.
  - `test_adding_a_digital_variant_is_refused`.
  - `test_out_of_stock_errors_are_shown_as_a_toast`.
  - `test_an_item_of_another_customer_cannot_be_changed`.
  - `test_empty_cart_offers_best_sellers`.
- [ ] Step 2: Run `php artisan test --filter=ShopCartTest`. Expected: FAIL.
- [ ] Step 3: Implement. Catch `ValidationException` → first message as the toast.
- [ ] Step 4: Run `php artisan test --filter='ShopCartTest|Cart'`. Expected: PASS.
- [ ] Step 5: Commit "Add a cart to the Telegram shop".

## Phase 3 — Checkout, KHQR, orders

### Task 5: Checkout with saved address, cash on delivery

**Files:**
- Create: migration `2026_12_18_000001_add_source_to_orders_table.php` (`source` string(20) nullable), `app/Services/Telegram/Shop/Checkout.php`
- Modify: `Order` (fillable/cast), `OrderResource` (`source`), `TelegramShop.php`, lang files, `CustomerOrderUpdates::orderPlaced` (payment line follows the order's method; it is fixed to COD today)
- Test: `tests/Feature/Telegram/ShopCheckoutTest.php`, plus one case in `TelegramOrderUpdatesTest`

**Interfaces:**
- Consumes: `CheckoutService::quote(...)`, `CheckoutService::place(Customer, int $addressId, ?string $coupon, string $idempotencyKey, ..., PaymentMethod $m)`.
- Produces:
  - Callbacks:
    - `checkout`: lists up to 5 saved addresses as `addr:<id>`, plus a URL button "Add an address on the website".
    - `addr:<id>`: quote, then the totals message with `pay:cod:<addr>` (when `cod_allowed`) and `pay:khqr:<addr>` (when `payments.khqr.enabled`).
    - `pay:<method>:<addr>`: place the order.
  - Idempotency key: `tg-{chat}-{callback message_id}`.
  - The order gets `source = telegram`, and the customer gets `telegram_order_updates = true`.

- [ ] Step 1: Write `ShopCheckoutTest`:
  - `test_checkout_lists_saved_addresses`.
  - `test_no_address_points_to_the_website`.
  - `test_choosing_an_address_shows_delivery_and_total`.
  - `test_cash_on_delivery_places_a_telegram_order`: `source=telegram`, the cart is emptied, an order-placed message is sent.
  - `test_tapping_pay_twice_places_one_order`.
  - `test_a_cart_with_an_ebook_cannot_check_out_here`: offers `rmdigital` and the website; `rmdigital` removes the digital lines.
  - `test_khqr_button_hidden_when_khqr_is_off`.
  - `test_another_customers_address_is_refused`.
  - In `TelegramOrderUpdatesTest`: `test_order_placed_message_names_khqr_for_khqr_orders`.
- [ ] Step 2: Run `php artisan test --filter='ShopCheckoutTest|TelegramOrderUpdatesTest'`. Expected: FAIL.
- [ ] Step 3: Implement.
- [ ] Step 4: Run `php artisan test --filter='ShopCheckoutTest|TelegramOrderUpdatesTest|Checkout'`. Expected: PASS.
- [ ] Step 5: Commit "Let customers check out in Telegram with cash on delivery".

### Task 6: KHQR in the chat

**Files:**
- Create: `app/Services/Telegram/Shop/KhqrImage.php`
- Modify: `composer.json` (`bacon/bacon-qr-code`), `TelegramBot.php` (`upload(string $method, array $params, string $field, string $bytes, string $filename)` multipart), `Checkout.php`, lang files
- Test: `tests/Feature/Telegram/ShopKhqrTest.php`

**Interfaces:**
- Produces:
  - `KhqrImage::png(string $payload): string`: PNG bytes, 600 px, GD renderer.
  - `pay:khqr:<addr>` → place (KHQR) → `KhqrPaymentService::qr($order, 'USD')` → upload the photo; the caption has the amount and expiry; button `paid:<orderId>`.
  - `paid:<id>` → `KhqrPaymentService::refresh`: paid → confirmation; still waiting → toast with minutes left; expired → message.

- [ ] Step 1: Write `ShopKhqrTest`:
  - `test_khqr_order_sends_a_qr_photo`: a multipart `sendPhoto` to the bot with a PNG body that starts with `\x89PNG`.
  - `test_ive_paid_confirms_a_paid_order`: simulate mode marks it paid.
  - `test_ive_paid_before_paying_says_not_yet`.
  - `test_ive_paid_for_someone_elses_order_is_refused`.
  - `test_png_renderer_makes_a_valid_image`: `imagecreatefromstring`.
- [ ] Step 2: Run `php artisan test --filter=ShopKhqrTest`. Expected: FAIL.
- [ ] Step 3: Run `composer require bacon/bacon-qr-code`, then implement.
- [ ] Step 4: Run `php artisan test --filter='ShopKhqrTest|Khqr'`. Expected: PASS.
- [ ] Step 5: Commit "Send the KHQR code in the Telegram chat".

### Task 7: My orders

**Files:** Modify `TelegramShop.php`, lang files. Test: `tests/Feature/Telegram/ShopOrdersTest.php`.
- Behaviour: the "My orders" button lists the last 5 orders (number, date, status label, total), each with a URL button to `{shop.url}/account/orders/{id}`. No orders → menu hint.
- [ ] Step 1: Write the tests:
  - `test_my_orders_lists_the_latest_five`.
  - `test_my_orders_needs_a_linked_account`.
  - `test_no_orders_says_so`.
- [ ] Step 2: Run them. Expected: FAIL.
- [ ] Step 3: Implement.
- [ ] Step 4: Run `php artisan test --filter=ShopOrdersTest`. Expected: PASS.
- [ ] Step 5: Commit "List recent orders in the Telegram shop".

## Phase 4 — Website, admin and docs

### Task 8: Expose and document

**Backend:**
- `GET /shop/features` adds `telegram_bot` (the @username, or null when the bot is off).
- OpenAPI: `Order.source`, the features field.
- `docs/API.md`, a "Telegram shop" section in `docs/WORKLOG.md`, and an operations note: the webhook re-registers at start-up and now asks for `callback_query`.
- Test: in `ShopMenuTest`, `test_features_name_the_bot`.

**Frontend** (`feature/telegram-shopping`):
- Regenerate types.
- Admin order detail and list show a "Telegram" source badge.
- The account page and footer show "Shop on Telegram" with a `t.me/<bot>` link when `telegram_bot` is set.
- Unit tests for both components.
- Lint, typecheck, test and build must pass, plus a Playwright pass on the admin order and the account page.

- [ ] Step 1: Write the tests (backend + frontend). Run them. Expected: FAIL.
- [ ] Step 2: Implement. Run them. Expected: PASS.
- [ ] Step 3: Commit in each repo ("Show orders placed in Telegram and link the Telegram shop").

## Phase 5 — Whole-flow verification
- Run the full backend suite and Pint: all green.
- Run all frontend checks: green.
- Runtime pass:
  1. Start a local fake Bot API (`php -S` script that records requests and answers `{"ok":true,...}`) and point `TELEGRAM_BOT_URL` at it.
  2. Post real update JSON (with the secret header) to `php artisan serve`, for a full conversation: search → add → cart → checkout → COD; then KHQR → "I've paid" in simulate mode.
  3. Read back the recorded Bot API calls and the order row (`source=telegram`).
- Push both branches, open the PRs, watch CI, fix until green. Do not merge.
