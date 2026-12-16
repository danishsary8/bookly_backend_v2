<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Offer;
use App\Models\Order;
use App\Models\StaffUser;
use App\Notifications\OrderStatusChangedNotification;
use App\Notifications\PaidOrderCancelledNotification;
use App\Services\Admin\AuditLogger;
use App\Services\Credit\CreditWallet;
use App\Services\Credit\Referrals;
use App\Services\Inventory\InventoryService;
use App\Services\Offers\PurchaseGifts;
use App\Services\Rewards\RewardCoupons;
use App\Services\Telegram\CustomerOrderUpdates;
use App\Support\SafeNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Every order status change goes through here so stock, coupons, payments and history stay consistent. */
class OrderStatusService
{
    /** Statuses staff can set by hand. `paid` comes from online payments (markPaid); `returned` from the returns flow. */
    public const STAFF_TARGETS = [OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered, OrderStatus::Cancelled];

    public function __construct(
        private readonly InventoryService $inventory,
        private readonly AuditLogger $audit,
    ) {}

    /** Customers may cancel only while the order is still pending. */
    public function cancelByCustomer(Order $order, ?string $reason = null): Order
    {
        return $this->transition($order, OrderStatus::Cancelled, null, $reason ? "Cancelled by customer: {$reason}" : 'Cancelled by customer.', customer: true);
    }

    /**
     * A cancel done by the system (e.g. the hourly demo reset): the same rule as a customer cancel (pending only, stock
     * and coupon use given back), but the history says it was automatic, not the customer's choice.
     */
    public function cancelAutomatically(Order $order, string $reason): Order
    {
        return $this->transition($order, OrderStatus::Cancelled, null, "Cancelled automatically: {$reason}", customer: true);
    }

    /**
     * An online payment arrived (KHQR payments design 3.2): pending -> paid, once. `$during` runs inside the same
     * transaction with the order locked (it marks the payment row). Throws ValidationException when the order is no
     * longer pending (already paid, or cancelled), so a payment can never be counted twice.
     */
    public function markPaid(Order $order, string $note, ?StaffUser $staff = null, ?\Closure $during = null): Order
    {
        return $this->transition($order, OrderStatus::Paid, $staff, $note, during: $during, system: true);
    }

    public function changeByStaff(Order $order, OrderStatus $to, StaffUser $staff, ?string $note = null): Order
    {
        return $this->transition($order, $to, $staff, $note);
    }

    /**
     * Called by the returns flow (inside its own transaction, with the order already locked) when every
     * returnable item has been refunded: the order becomes `returned` and its collected payment `refunded`.
     */
    public function markReturned(Order $lockedOrder, StaffUser $staff, ?string $note = null): void
    {
        if (! $lockedOrder->status->canTransitionTo(OrderStatus::Returned)) {
            throw ValidationException::withMessages(['status' => "An order cannot move from {$lockedOrder->status->value} to returned."]);
        }

        $from = $lockedOrder->status;
        $lockedOrder->payments()->where('status', PaymentStatus::Succeeded)->update(['status' => PaymentStatus::Refunded]);
        $lockedOrder->update(['status' => OrderStatus::Returned]);
        app(RewardCoupons::class)->voidFor($lockedOrder);
        $lockedOrder->statusHistory()->create(['status' => OrderStatus::Returned, 'note' => $note, 'changed_by_staff_id' => $staff->id]);
        $this->audit->custom($staff, 'status_changed', $lockedOrder, ['status' => $from->value], ['status' => OrderStatus::Returned->value, 'note' => $note]);
    }

    private function transition(Order $order, OrderStatus $to, ?StaffUser $staff, ?string $note, bool $customer = false, ?\Closure $during = null, bool $system = false): Order
    {
        $updated = DB::transaction(function () use ($order, $to, $staff, $note, $customer, $during, $system) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if ($customer && $from !== OrderStatus::Pending) {
                $hasDigital = $locked->items()->with('variant')->get()->contains(fn ($item) => $item->variant->format->isDigital());
                if ($hasDigital || ! ($locked->is_waiting_stock && in_array($from, [OrderStatus::Paid, OrderStatus::Processing], true))) {
                    throw ValidationException::withMessages(['status' => __('messages.order_not_cancellable')]);
                }
            }
            if ($staff && ! $system && ! in_array($to, self::STAFF_TARGETS, true)) {
                throw ValidationException::withMessages(['status' => "Staff cannot set an order to {$to->value}."]);
            }
            if (! $from->canTransitionTo($to)) {
                throw ValidationException::withMessages(['status' => "An order cannot move from {$from->value} to {$to->value}."]);
            }
            if ($from === OrderStatus::Pending && $to === OrderStatus::Processing && $locked->payment_method === PaymentMethod::Khqr) {
                throw ValidationException::withMessages(['status' => 'Confirm KHQR payment before moving this order to processing.']);
            }

            // Persist the new status and clear is_waiting_stock before undoOrder() restores stock,
            // so FIFO preorder allocation cannot allocate the cancelled order's stock back to itself.
            $locked->update([
                'status' => $to,
                'is_waiting_stock' => $to === OrderStatus::Cancelled ? false : $locked->is_waiting_stock,
            ]);

            if ($to === OrderStatus::Cancelled) {
                $this->undoOrder($locked, $staff, $from);
            }
            if ($during !== null) {
                $during($locked);
            }
            if ($to === OrderStatus::Delivered && $locked->payment_method->value === 'cod') {
                // Cash on delivery: the courier collects the money on delivery.
                $locked->payments()->where('status', PaymentStatus::Pending)->update(['status' => PaymentStatus::Succeeded]);
            }

            $locked->statusHistory()->create(['status' => $to, 'note' => $note, 'changed_by_staff_id' => $staff?->id]);

            if ($staff) {
                $this->audit->custom($staff, 'status_changed', $locked, ['status' => $from->value], ['status' => $to->value, 'note' => $note]);
            }

            return $locked;
        });

        // A reward coupon for the next order, once the money is in: paid by KHQR, or delivered (cash). After the commit.
        if ($to === OrderStatus::Delivered || ($to === OrderStatus::Paid && $updated->payment_method === PaymentMethod::Khqr)) {
            app(RewardCoupons::class)->issueFor($updated);
        }

        // After the commit, so a mail outage can never undo or block the status change.
        if (OrderStatusChangedNotification::covers($to)) {
            SafeNotifier::toCustomer($updated->customer, new OrderStatusChangedNotification($updated, $to, $note));
            app(CustomerOrderUpdates::class)->orderStatusChanged($updated, $to, $note);
        }

        return $updated;
    }

    /** Cancellation: stock back on the shelf, the coupon use given back, the pending payment marked failed. */
    private function undoOrder(Order $order, ?StaffUser $staff, OrderStatus $previousStatus): void
    {
        $items = $order->items()->with('variant')->orderBy('book_variant_id')->get();

        foreach ($items as $item) {
            if (! $item->variant->format->isDigital()) {
                $this->inventory->restoreForCancellation($item->book_variant_id, $item->quantity, $order, $staff);
            }
        }

        if ($order->coupon_id) {
            $order->coupon()->lockForUpdate()->first()?->decrement('used_count');
        }
        // The offer use goes back too. offer_id is null when there was no offer or the offer was deleted; never below 0.
        if ($order->offer_id) {
            Offer::whereKey($order->offer_id)->lockForUpdate()->first();
            Offer::whereKey($order->offer_id)->where('used_count', '>', 0)->decrement('used_count');
        }

        $order->payments()->where('status', PaymentStatus::Pending)->update(['status' => PaymentStatus::Failed]);
        // Money already collected (a paid order waiting for stock) is not given back by the system: tell staff.
        foreach ($order->payments()->where('status', PaymentStatus::Succeeded)->get() as $paid) {
            $order->statusHistory()->create([
                'status' => $previousStatus,
                'note' => "Cancelled after payment ({$paid->amount} {$paid->currency}): refund the customer by hand.",
                'changed_by_staff_id' => $staff?->id,
            ]);
            $payload = [
                'order_id' => $order->id, 'order_number' => $order->order_number, 'amount' => (string) $paid->amount, 'currency' => $paid->currency,
            ];
            DB::afterCommit(function () use ($payload): void {
                try {
                    Notification::send(StaffUser::active()->get(), new PaidOrderCancelledNotification($payload));
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }
        if ($order->credit_used_cents > 0) {
            app(CreditWallet::class)->move($order->customer, $order->credit_used_cents, 'order-cancel:'.$order->id);
        }
        app(PurchaseGifts::class)->restore($order);
        app(Referrals::class)->voidForOrder($order);
        app(RewardCoupons::class)->voidFor($order);
    }
}
