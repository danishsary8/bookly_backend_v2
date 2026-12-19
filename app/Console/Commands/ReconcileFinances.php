<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileFinances extends Command
{
    protected $signature = 'finance:reconcile';

    protected $description = 'Print a read-only financial snapshot as JSON. Exit 1 if records need review.';

    public function handle(): int
    {
        // One PostgreSQL snapshot. Never net KHR receipts against USD refunds.
        $row = DB::selectOne(<<<'SQL'
            WITH receipts AS (
                SELECT order_id, provider, currency, amount, status FROM payments
                WHERE status IN ('succeeded', 'refunded')
            ), totals AS (
                SELECT provider, currency, status, count(*) AS payments, sum(amount)::text AS amount
                FROM receipts GROUP BY provider, currency, status
            ), restorations AS (
                SELECT customer_id, 'order-cancel:' || id AS reference, credit_used_cents AS cents
                FROM orders WHERE status = 'cancelled' AND credit_used_cents > 0
                UNION ALL
                SELECT customer_id, 'order-return:' || id, credit_refund_cents
                FROM returns WHERE status = 'refunded' AND credit_refund_cents > 0
            )
            SELECT
                (SELECT json_agg(t ORDER BY currency, provider, status) FROM totals t) AS receipts,
                (SELECT coalesce(sum(balance_cents), 0) FROM credit_wallets) AS wallet_cents,
                (SELECT coalesce(sum(refund_amount * 100), 0)::bigint FROM returns WHERE status = 'refunded') AS refunds_cents,
                (SELECT coalesce(sum(credit_refund_cents), 0) FROM returns WHERE status = 'refunded') AS restored_cents,
                (SELECT count(*) FROM (
                    SELECT w.id FROM credit_wallets w LEFT JOIN credit_ledger_entries e ON e.credit_wallet_id = w.id
                    GROUP BY w.id HAVING w.balance_cents <> coalesce(sum(e.amount_cents), 0)
                ) mismatches) AS wallet_mismatch,
                (SELECT count(*) FROM (SELECT order_id FROM receipts GROUP BY order_id HAVING count(*) > 1) duplicates) AS multiple_receipts,
                (SELECT count(*) FROM payments WHERE raw_response->'additional_payment' IS NOT NULL) AS additional_qr_receipts,
                (SELECT count(DISTINCT o.id) FROM orders o JOIN receipts r ON r.order_id = o.id
                    WHERE o.status = 'cancelled') AS paid_cancellation,
                (SELECT count(*) FROM restorations r WHERE NOT EXISTS (
                    SELECT 1 FROM credit_wallets w JOIN credit_ledger_entries e ON e.credit_wallet_id = w.id
                    WHERE w.customer_id = r.customer_id AND e.reference = r.reference AND e.amount_cents = r.cents
                )) AS missing_restoration
            SQL);

        $exceptions = [
            'wallet_mismatch' => (int) $row->wallet_mismatch,
            'multiple_receipts' => (int) $row->multiple_receipts,
            'additional_qr_receipts' => (int) $row->additional_qr_receipts,
            'paid_cancellation' => (int) $row->paid_cancellation,
            'missing_restoration' => (int) $row->missing_restoration,
        ];
        $this->line(json_encode([
            'as_of' => now()->toIso8601String(),
            'receipts' => json_decode($row->receipts ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'wallet_usd_cents' => (int) $row->wallet_cents,
            'refund_usd_cents' => (int) $row->refunds_cents,
            'refund_to_wallet_usd_cents' => (int) $row->restored_cents,
            'exceptions' => $exceptions,
        ], JSON_THROW_ON_ERROR));

        return array_sum($exceptions) ? self::FAILURE : self::SUCCESS;
    }
}
