# Daily financial close

The finance owner should run `php artisan finance:reconcile` in the backend against a read-only database account or replica after each business day in Asia/Phnom_Penh. Keep the timestamped JSON in restricted accounting storage. The command reads one PostgreSQL snapshot of all retained records and makes no corrections or external calls. Run off peak because it aggregates the payment and ledger tables.

## Reading the snapshot

- The receipts array groups recorded payments by provider, currency and status. Amounts are decimal strings in that currency. Never add riel to dollars. Refunded rows show the original receipt face value. Never subtract that face value as a proxy for a partial refund.
- The three balance and refund fields are integer USD cents. Wallet balance is a liability. Total return refunds include the restored wallet portion. The remainder covers cash, transfers and customer coupons. Use return records by method to separate cash from coupon liability. Legacy records without a method require manual review.
- Exit 0 means the listed checks found no exceptions. Exit 1 with valid JSON means review is needed. Missing or invalid JSON means the run failed. Keep the prior snapshot and retry after correcting the operational error. Counts overlap and historical exceptions remain until the underlying records change.
- Compare each provider's settlement export against order receipts and staff payment notes, then compare delivered COD with the courier cash sheet. Match individual refunds to approved returns and payout evidence. Use transaction dates and the order's recorded exchange rate. Snapshot differences alone cannot establish daily revenue because a payment can move between buckets.
- Record business date, currency, provider, opening and closing totals, actual settlement, variance, affected internal order IDs, reviewer and resolution in the restricted close log. A second reviewer should sign off exceptions. Do not copy raw bank responses or customer data into issues.

| Exception | Counted unit | Follow-up |
| --- | --- | --- |
| wallet_mismatch | Wallet whose signed ledger sum differs from balance | Check the opening entry and movements in sequence. Stop manual adjustments until reviewed. |
| missing_restoration | Cancellation or refunded return without its exact wallet credit | Check customer, amount and journal reference before any correction. |
| multiple_receipts | Order with multiple succeeded or refunded payment rows | Check each settlement and currency. Do not fulfil twice. |
| additional_qr_receipts | Closed QR with separately recorded additional payment | Check both bank receipts. The extra transaction is excluded from sale totals. |
| paid_cancellation | Cancelled order with a recorded receipt | Verify any manual refund against the bank before acting. |

## State and accounting rules

1. Website and Telegram use CheckoutService for price checks, stock locking and idempotent placement. Telegram uses the selected saved address and checks the displayed amount. It passes no coupon and does not opt into wallet spending. Use the website for these options.
2. Checkout records order value before wallet funding. Debit the wallet once under `order:{id}`. A $10 order funded by $3 wallet leaves $7 to collect. A fully funded order is paid with no external receipt. A changed expected amount requires review before retry.
3. COD remains pending until delivery. KHQR success marks the matching payment succeeded, closes alternate pending QRs and advances the pending order to paid. Staff must choose the matching payment when multiple QRs exist. A transport outage or uncertain bank response needs a retry. Confirmed unpaid expiry permits cancellation. A late receipt never reopens the order.
4. Deduct physical variants at sale and track waiting stock separately. Digital lines do not consume shelf stock. On eligible cancellation restore physical quantities, release coupon usage, restore gifts, void applicable rewards, fail pending payments and return wallet funds under `order-cancel:{id}`. Escalate money collected before cancellation for manual handling.
5. A return moves from requested to approved or rejected. Approved returns may be rejected or refunded. Restock accepted physical copies at refund. Allocate discounted goods cumulatively in cents, subtracting prior refunds. The wallet share is the truncated cumulative refund times original credit divided by order value, less prior wallet restorations. Credit it under `order-return:{return_id}`. Pay only the remainder externally.
6. Example: two $10 physical copies funded by $10 wallet and $10 COD give $5 wallet and $5 external per copy. Store credit replaces only the external part with a fixed, single-use, customer-bound coupon valid through the shop day 12 months later. It does not increase the wallet. When all returnable copies are refunded the order becomes returned and successful payment rows become refunded. Keep eligible ebooks accessible on mixed orders.

## Authority

Order viewing uses `orders:view`. Status changes, manual payment confirmation and return approval, rejection and refund use `orders:manage` or admin. Payment settings reads use `catalog:view` or admin. Payment settings changes and reports are administrator actions. The command is a server-side operator tool, with no public route. Independent payout review is an operating procedure, not an enforced second approval. Recheck permissions when assignments change.
