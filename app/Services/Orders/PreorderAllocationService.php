<?php

namespace App\Services\Orders;

use App\Enums\OrderStatus;
use App\Models\BookVariant;
use App\Models\Order;
use App\Models\StaffUser;
use App\Notifications\OrderReadyToShipNotification;
use App\Notifications\PreorderDelayedNotification;
use App\Notifications\PreorderReleasedNotification;
use App\Services\Telegram\OpsAlerts;
use App\Support\SafeNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class PreorderAllocationService
{
    public function __construct(
        private readonly OpsAlerts $opsAlerts,
    ) {}

    /**
     * Allocates stock for waiting orders in FIFO order (oldest placed_at first).
     * Called whenever stock of a variant increases (restock, adjustment, cancellation)
     * or when release date arrives.
     *
     * @return list<Order> orders that became ready to ship
     */
    public function allocateForVariant(BookVariant $variant): array
    {
        return DB::transaction(function () use ($variant) {
            $lockedVariant = BookVariant::whereKey($variant->id)->lockForUpdate()->firstOrFail();

            // Find all active waiting orders that have this variant
            $orders = Order::where('is_waiting_stock', true)
                ->whereIn('status', [OrderStatus::Pending, OrderStatus::Paid, OrderStatus::Processing])
                ->whereHas('items', fn ($q) => $q->where('book_variant_id', $lockedVariant->id))
                ->orderBy('placed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($orders->isEmpty()) {
                return [];
            }

            // Calculate available physical stock for allocation:
            // Since stock was decremented at checkout, total physical stock available for waiting
            // demand is: current_stock + total_waiting_demand_for_variant.
            $totalWaitingForVariant = 0;
            $orderVariantDemands = [];
            foreach ($orders as $order) {
                $qty = (int) $order->items->where('book_variant_id', $lockedVariant->id)->sum('quantity');
                $totalWaitingForVariant += $qty;
                $orderVariantDemands[$order->id] = $qty;
            }

            $availableStock = $lockedVariant->stock_quantity + $totalWaitingForVariant;

            // Determine which orders have their variant requirement covered in FIFO order
            $allocatedOrders = [];
            $usedStock = 0;
            $now = Carbon::now();

            foreach ($orders as $order) {
                $demand = $orderVariantDemands[$order->id] ?? 0;
                $variantCovered = false;

                // Check pre-order release requirement
                $isPreorder = $lockedVariant->release_date !== null && $lockedVariant->release_date->isAfter($now->copy()->endOfDay());
                if (! $isPreorder) {
                    // Preorder has released or normal/backorder variant
                    if ($usedStock + $demand <= $availableStock) {
                        $usedStock += $demand;
                        $variantCovered = true;
                    }
                }

                if (! $variantCovered) {
                    // Since orders are FIFO, if this order cannot be covered, subsequent orders for this variant wait
                    break;
                }

                // Check if ALL lines of this order are now ready
                if ($this->isOrderFullyReady($order, $lockedVariant->id)) {
                    $order->update(['is_waiting_stock' => false]);
                    $this->notifyReadyToShip($order);
                    $allocatedOrders[] = $order;
                }
            }

            return $allocatedOrders;
        });
    }

    /**
     * Checks if all items in an order are ready (released and stock available).
     */
    private function isOrderFullyReady(Order $order, ?int $justAllocatedVariantId = null): bool
    {
        $items = $order->items()->with('variant')->get();
        $now = Carbon::now();

        foreach ($items as $item) {
            $v = $item->variant;
            if (! $v) {
                continue;
            }

            // Digital items are always ready
            if ($v->format->isDigital()) {
                continue;
            }

            // If item has a future release date, not ready
            if ($item->is_preorder && $v->release_date !== null && $v->release_date->isAfter($now->copy()->endOfDay())) {
                return false;
            }

            if ($v->id === $justAllocatedVariantId || $v->stock_quantity >= 0) {
                continue;
            }

            // Checkout deducted every reservation. Only demand behind this order
            // in the FIFO queue can absorb the deficit without blocking it.
            $laterDemand = Order::where('is_waiting_stock', true)
                ->whereIn('status', [OrderStatus::Pending, OrderStatus::Paid, OrderStatus::Processing])
                ->whereRaw('(orders.placed_at, orders.id) > (?, ?)', [$order->placed_at, $order->id])
                ->join('order_items', 'order_items.order_id', '=', 'orders.id')
                ->where('order_items.book_variant_id', $v->id)
                ->sum('order_items.quantity');

            if ($laterDemand + $v->stock_quantity < 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Releases all pre-orders whose release date has arrived (<= today).
     * Dispatches customer release emails and allocates waiting orders FIFO.
     * Only recently released variants (within last 3 days) send customer emails,
     * and each order+variant gets the email at most once (cached 30 days).
     *
     * @return int count of released variants
     */
    public function releasePreorders(): int
    {
        $today = Carbon::today();
        $minReleaseDate = $today->copy()->subDays(3);

        $variants = BookVariant::whereNotNull('release_date')
            ->where('release_date', '<=', $today->toDateString())
            ->with(['book'])
            ->get();

        $count = 0;
        foreach ($variants as $variant) {
            // Find waiting orders containing this variant
            $orders = Order::where('is_waiting_stock', true)
                ->whereIn('status', [OrderStatus::Pending, OrderStatus::Paid, OrderStatus::Processing])
                ->whereHas('items', fn ($q) => $q->where('book_variant_id', $variant->id))
                ->with(['customer', 'items'])
                ->get();

            if ($orders->isEmpty()) {
                continue;
            }

            // Only email if the release date is within the last 3 days
            $isRecentlyReleased = $variant->release_date !== null
                && $variant->release_date->copy()->startOfDay()->greaterThanOrEqualTo($minReleaseDate)
                && $variant->release_date->copy()->startOfDay()->lessThanOrEqualTo($today);

            if ($isRecentlyReleased) {
                foreach ($orders as $order) {
                    if ($order->customer && $order->items->contains(
                        fn ($item) => $item->book_variant_id === $variant->id && $item->is_preorder
                    )) {
                        $cacheKey = "preorder-released:{$order->id}:{$variant->id}";
                        if (Cache::add($cacheKey, true, now()->addDays(30))) {
                            SafeNotifier::toCustomer($order->customer, new PreorderReleasedNotification($order, $variant));
                        }
                    }
                }
            }

            $this->allocateForVariant($variant);
            $count++;
        }

        return $count;
    }

    /**
     * When staff changes the release date of a pre-order variant, updates expected dates
     * and sends delay notification email to all waiting customers.
     */
    public function delayPreorder(BookVariant $variant, string $newDate, ?string $note = null): void
    {
        $orders = Order::where('is_waiting_stock', true)
            ->whereIn('status', [OrderStatus::Pending, OrderStatus::Paid, OrderStatus::Processing])
            ->whereHas('items', fn ($q) => $q->where('book_variant_id', $variant->id))
            ->with(['customer', 'items'])
            ->get();

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                if ($item->book_variant_id === $variant->id) {
                    $item->update(['expected_date' => $newDate]);
                }
            }

            $maxDate = $order->items()->max('expected_date');
            $order->update(['expected_ship_date' => $maxDate]);

            if ($order->customer) {
                SafeNotifier::toCustomer($order->customer, new PreorderDelayedNotification($order, $variant, $newDate, $note));
            }
        }
    }

    private function notifyReadyToShip(Order $order): void
    {
        // Telegram ops alert
        $this->opsAlerts->orderReadyToShip($order);

        // Staff notification
        $staff = StaffUser::active()->get();
        if ($staff->isNotEmpty()) {
            Notification::send($staff, new OrderReadyToShipNotification($order));
        }
    }
}
