<?php

namespace Tests\Feature\Orders;

use App\Enums\BookFormat;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\BookVariant;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\StaffUser;
use App\Notifications\OrderReadyToShipNotification;
use App\Notifications\PaidOrderCancelledNotification;
use App\Notifications\PreorderDelayedNotification;
use App\Notifications\PreorderReleasedNotification;
use App\Services\Orders\PreorderAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ActsAsStaff;
use Tests\TestCase;

class PreorderBackorderTest extends TestCase
{
    use ActsAsStaff, RefreshDatabase;

    private Customer $customer;

    private CustomerAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['shop.shipping_fees' => ['phnom_penh' => '1.50', 'provinces' => '3.00']]);
        $this->customer = Customer::factory()->create();
        $this->address = CustomerAddress::factory()->for($this->customer)->create(['city' => 'Phnom Penh']);
        $this->withToken($this->customer->createToken('t', ['customer'])->plainTextToken);
    }

    private function addToCart(BookVariant $variant, int $quantity = 1): void
    {
        $this->postJson('/api/v1/cart/items', ['book_variant_id' => $variant->id, 'quantity' => $quantity])->assertCreated();
    }

    private function checkout(array $body = [], string $key = 'checkout-key-preorder')
    {
        return $this->withHeader('Idempotency-Key', $key)->postJson('/api/v1/checkout', [
            'address_id' => $this->address->id, 'payment_method' => 'cod', ...$body,
        ]);
    }

    public function test_preorder_checkout_creates_waiting_order_with_future_date(): void
    {
        $futureDate = Carbon::today()->addDays(20)->toDateString();
        $preorderVariant = BookVariant::factory()->format(BookFormat::Hardcover)->create([
            'price_usd' => '25.00',
            'stock_quantity' => 0,
            'release_date' => $futureDate,
            'allow_backorder' => false,
        ]);

        $this->addToCart($preorderVariant, 1);

        $res = $this->checkout([], 'checkout-preorder-1')->assertCreated()
            ->assertJsonPath('data.is_waiting_stock', true)
            ->assertJsonPath('data.expected_ship_date', $futureDate)
            ->assertJsonPath('data.can_cancel', true)
            ->assertJsonPath('data.items.0.is_preorder', true)
            ->assertJsonPath('data.items.0.is_backorder', false)
            ->assertJsonPath('data.items.0.expected_date', $futureDate);

        // Variant stock decremented into negative
        $this->assertSame(-1, $preorderVariant->fresh()->stock_quantity);

        $order = Order::find($res->json('data.id'));
        $this->assertTrue($order->is_waiting_stock);
        $this->assertSame($futureDate, $order->expected_ship_date->toDateString());
    }

    public function test_backorder_checkout_allows_zero_stock_and_goes_negative(): void
    {
        $backorderVariant = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '18.00',
            'stock_quantity' => 0,
            'release_date' => null,
            'allow_backorder' => true,
        ]);

        $this->addToCart($backorderVariant, 2);

        $res = $this->checkout([], 'checkout-backorder-1')->assertCreated()
            ->assertJsonPath('data.is_waiting_stock', true)
            ->assertJsonPath('data.can_cancel', true)
            ->assertJsonPath('data.items.0.is_preorder', false)
            ->assertJsonPath('data.items.0.is_backorder', true);

        $this->assertSame(-2, $backorderVariant->fresh()->stock_quantity);

        $order = Order::find($res->json('data.id'));
        $this->assertTrue($order->is_waiting_stock);
    }

    public function test_normal_out_of_stock_variant_cannot_be_added_or_oversold(): void
    {
        $normalVariant = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '15.00',
            'stock_quantity' => 0,
            'release_date' => null,
            'allow_backorder' => false,
        ]);

        $this->postJson('/api/v1/cart/items', [
            'book_variant_id' => $normalVariant->id,
            'quantity' => 1,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['quantity']);
    }

    public function test_mixed_cart_checkout_has_single_shipping_and_waiting_status(): void
    {
        $inStock = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '12.00',
            'stock_quantity' => 10,
        ]);

        $futureDate = Carbon::today()->addDays(14)->toDateString();
        $preorder = BookVariant::factory()->format(BookFormat::Hardcover)->create([
            'price_usd' => '30.00',
            'stock_quantity' => 0,
            'release_date' => $futureDate,
        ]);

        $this->addToCart($inStock, 1);
        $this->addToCart($preorder, 1);

        // Preview returns shipping notice
        $preview = $this->postJson('/api/v1/checkout/preview', ['address_id' => $this->address->id])->assertOk();
        $preview->assertJsonPath('data.has_preorder', true);
        $preview->assertJsonPath('data.expected_ship_date', $futureDate);
        $this->assertStringContainsString('Ships when all items are ready', $preview->json('data.shipping_notice'));

        // Checkout
        $res = $this->checkout([], 'checkout-mixed-1')->assertCreated()
            ->assertJsonPath('data.is_waiting_stock', true)
            ->assertJsonPath('data.expected_ship_date', $futureDate);

        $order = Order::find($res->json('data.id'));
        $this->assertTrue($order->is_waiting_stock);
        $this->assertSame(9, $inStock->fresh()->stock_quantity);
        $this->assertSame(-1, $preorder->fresh()->stock_quantity);
    }

    public function test_fifo_stock_allocation_when_admin_restocks(): void
    {
        $token = $this->staffToken(admin: true);
        $variant = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '20.00',
            'stock_quantity' => 0,
            'allow_backorder' => true,
        ]);

        // Customer A orders 2 copies
        $this->addToCart($variant, 2);
        $resA = $this->checkout([], 'order-a-12345')->assertCreated();
        $orderA = Order::find($resA->json('data.id'));
        $orderA->update(['status' => OrderStatus::Processing, 'placed_at' => now()->subMinutes(10)]);

        // Customer B orders 1 copy
        $customerB = Customer::factory()->create();
        $addressB = CustomerAddress::factory()->for($customerB)->create();
        $tokenB = $customerB->createToken('tb', ['customer'])->plainTextToken;
        $this->asToken($tokenB)->postJson('/api/v1/cart/items', ['book_variant_id' => $variant->id, 'quantity' => 1])->assertCreated();
        $resB = $this->asToken($tokenB)->withHeader('Idempotency-Key', 'order-b-12345')->postJson('/api/v1/checkout', [
            'address_id' => $addressB->id, 'payment_method' => 'cod',
        ])->assertCreated();
        $orderB = Order::find($resB->json('data.id'));
        $orderB->update(['status' => OrderStatus::Processing, 'placed_at' => now()->subMinutes(5)]);

        $this->assertSame(-3, $variant->fresh()->stock_quantity);
        $this->assertTrue($orderA->fresh()->is_waiting_stock);
        $this->assertTrue($orderB->fresh()->is_waiting_stock);

        // Admin restocks 2 copies
        $this->asToken($token)
            ->postJson("/api/v1/staff/variants/{$variant->id}/restock", [
                'quantity' => 2,
                'supplier' => 'Phnom Penh Press',
            ])->assertOk();

        // Variant stock is now -1 (-3 + 2)
        $this->assertSame(-1, $variant->fresh()->stock_quantity);

        // Order A (demanded 2) was placed first -> Allocated!
        $this->assertFalse($orderA->fresh()->is_waiting_stock);

        // Order B (demanded 1) was placed second -> Still waiting!
        $this->assertTrue($orderB->fresh()->is_waiting_stock);

        // Staff was notified for Order A
        Notification::assertSentTo(StaffUser::all(), OrderReadyToShipNotification::class, function ($n) use ($orderA) {
            return $n->order->id === $orderA->id;
        });
    }

    public function test_check_releases_command_dispatches_customer_release_email_and_allocates_order(): void
    {
        $today = Carbon::today()->toDateString();
        $variant = BookVariant::factory()->format(BookFormat::Hardcover)->create([
            'price_usd' => '30.00',
            'stock_quantity' => 5, // arrived already or has stock
            'release_date' => now()->addWeek()->toDateString(),
        ]);

        $this->addToCart($variant, 1);
        $res = $this->checkout([], 'order-release-check')->assertCreated();
        $order = Order::find($res->json('data.id'));
        $variant->update(['release_date' => $today]);

        $this->artisan('preorders:check-releases')->assertSuccessful();

        // Customer receives release email
        Notification::assertSentTo($this->customer, PreorderReleasedNotification::class, function ($n) use ($order, $variant) {
            return $n->order->id === $order->id && $n->variant->id === $variant->id;
        });

        // Order is allocated
        $this->assertFalse($order->fresh()->is_waiting_stock);
    }

    public function test_customer_can_cancel_waiting_order_before_shipping_and_stock_is_restored(): void
    {
        $variant = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '15.00',
            'stock_quantity' => 0,
            'allow_backorder' => true,
        ]);

        $this->addToCart($variant, 1);
        $res = $this->checkout([], 'order-cancel-test')->assertCreated();
        $order = Order::find($res->json('data.id'));
        $this->assertSame(-1, $variant->fresh()->stock_quantity);

        // Move to processing (paid/processing waiting order)
        $order->update(['status' => OrderStatus::Processing]);
        $this->assertTrue($order->fresh()->is_waiting_stock);

        // Customer cancels before shipping
        $this->postJson("/api/v1/orders/{$order->id}/cancel", [
            'reason' => 'Changed my mind',
        ])->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertFalse($order->fresh()->is_waiting_stock);

        // Stock restored back to 0
        $this->assertSame(0, $variant->fresh()->stock_quantity);
    }

    public function test_staff_updates_release_date_delays_and_notifies_customers(): void
    {
        $token = $this->staffToken(admin: true);
        $initialDate = Carbon::today()->addDays(10)->toDateString();
        $delayedDate = Carbon::today()->addDays(25)->toDateString();

        $variant = BookVariant::factory()->format(BookFormat::Hardcover)->create([
            'price_usd' => '25.00',
            'stock_quantity' => 0,
            'release_date' => $initialDate,
        ]);

        $this->addToCart($variant, 1);
        $res = $this->checkout([], 'order-delay-test')->assertCreated();
        $order = Order::find($res->json('data.id'));

        // Staff updates variant with a later release date
        $this->asToken($token)
            ->patchJson("/api/v1/staff/variants/{$variant->id}", [
                'release_date' => $delayedDate,
                'delay_note' => 'Publisher delayed container shipment',
            ])->assertOk();

        // Customer receives delay notification
        Notification::assertSentTo($this->customer, PreorderDelayedNotification::class, function ($n) use ($order, $delayedDate) {
            return $n->order->id === $order->id && $n->newDate === $delayedDate;
        });

        // Expected dates updated
        $this->assertSame($delayedDate, $order->fresh()->expected_ship_date->toDateString());
        $this->assertSame($delayedDate, $order->fresh()->items->first()->expected_date->toDateString());
    }

    public function test_staff_can_filter_orders_by_waiting_status(): void
    {
        $token = $this->staffToken(admin: true);
        $waitingOrder = Order::factory()->create([
            'is_waiting_stock' => true,
            'status' => OrderStatus::Processing,
        ]);
        $normalOrder = Order::factory()->create([
            'is_waiting_stock' => false,
            'status' => OrderStatus::Processing,
        ]);

        $res = $this->asToken($token)
            ->getJson('/api/v1/staff/orders?status=waiting')
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertContains($waitingOrder->id, $ids);
        $this->assertNotContains($normalOrder->id, $ids);
    }

    public function test_preorder_released_email_sent_only_once_per_order_variant_and_respects_3_day_window(): void
    {
        $today = Carbon::today()->toDateString();

        // Place genuine preorders before changing the release dates.
        $variantA = BookVariant::factory()->format(BookFormat::Hardcover)->create([
            'price_usd' => '25.00',
            'stock_quantity' => 0,
            'release_date' => now()->addWeek()->toDateString(),
            'allow_backorder' => true,
        ]);

        // Order 1 by Customer 1
        $this->addToCart($variantA, 1);
        $res1 = $this->checkout([], 'order-multi-rel-1')->assertCreated();
        $order1 = Order::find($res1->json('data.id'));
        $order1->update(['is_waiting_stock' => true, 'status' => OrderStatus::Processing]);

        // Order 2 by Customer 2 for same variant
        $customer2 = Customer::factory()->create();
        $address2 = CustomerAddress::factory()->for($customer2)->create();
        $token2 = $customer2->createToken('t2', ['customer'])->plainTextToken;
        $this->asToken($token2)->postJson('/api/v1/cart/items', ['book_variant_id' => $variantA->id, 'quantity' => 1])->assertCreated();
        $res2 = $this->asToken($token2)->withHeader('Idempotency-Key', 'order-multi-rel-2')->postJson('/api/v1/checkout', [
            'address_id' => $address2->id,
            'payment_method' => 'cod',
        ])->assertCreated();
        $order2 = Order::find($res2->json('data.id'));
        $order2->update(['is_waiting_stock' => true, 'status' => OrderStatus::Processing]);

        // Variant B released 10 days ago (old release, out of stock)
        $variantB = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '15.00',
            'stock_quantity' => 0,
            'release_date' => now()->addWeek()->toDateString(),
            'allow_backorder' => true,
        ]);
        $customer3 = Customer::factory()->create();
        $address3 = CustomerAddress::factory()->for($customer3)->create();
        $token3 = $customer3->createToken('t3', ['customer'])->plainTextToken;
        $this->asToken($token3)->postJson('/api/v1/cart/items', ['book_variant_id' => $variantB->id, 'quantity' => 1])->assertCreated();
        $res3 = $this->asToken($token3)->withHeader('Idempotency-Key', 'order-multi-rel-3')->postJson('/api/v1/checkout', [
            'address_id' => $address3->id,
            'payment_method' => 'cod',
        ])->assertCreated();
        $order3 = Order::find($res3->json('data.id'));
        $order3->update(['is_waiting_stock' => true, 'status' => OrderStatus::Processing]);

        $variantA->update(['release_date' => $today]);
        $variantB->update(['release_date' => Carbon::today()->subDays(10)->toDateString()]);

        // Run 1: customer 1 & customer 2 receive email; customer 3 (released 10 days ago) does NOT receive email
        $this->artisan('preorders:check-releases')->assertSuccessful();
        Notification::assertSentToTimes($this->customer, PreorderReleasedNotification::class, 1);
        Notification::assertSentToTimes($customer2, PreorderReleasedNotification::class, 1);
        Notification::assertNotSentTo($customer3, PreorderReleasedNotification::class);

        // Run 2: running immediately again sends 0 duplicate emails
        $this->artisan('preorders:check-releases')->assertSuccessful();
        Notification::assertSentToTimes($this->customer, PreorderReleasedNotification::class, 1);
        Notification::assertSentToTimes($customer2, PreorderReleasedNotification::class, 1);

        // Run 3: running a 3rd time still sends 0 duplicate emails
        $this->artisan('preorders:check-releases')->assertSuccessful();
        Notification::assertSentToTimes($this->customer, PreorderReleasedNotification::class, 1);
        Notification::assertSentToTimes($customer2, PreorderReleasedNotification::class, 1);

        // Next day: advance time by 1 day
        Carbon::setTestNow(Carbon::today()->addDay()->setHour(10));
        $this->artisan('preorders:check-releases')->assertSuccessful();
        Notification::assertSentToTimes($this->customer, PreorderReleasedNotification::class, 1);
        Notification::assertSentToTimes($customer2, PreorderReleasedNotification::class, 1);
        Notification::assertNotSentTo($customer3, PreorderReleasedNotification::class);

        // Allocation still happens when stock arrives:
        // Restock variant A with 1 copy -> Order 1 (placed earlier) should be allocated
        $order1->update(['placed_at' => now()->subHours(2)]);
        $order2->update(['placed_at' => now()->subHour()]);
        $variantA->increment('stock_quantity', 1);

        $this->artisan('preorders:check-releases')->assertSuccessful();
        $this->assertFalse($order1->fresh()->is_waiting_stock);
        $this->assertTrue($order2->fresh()->is_waiting_stock);

        // No new release emails were sent during allocation run
        Notification::assertSentToTimes($this->customer, PreorderReleasedNotification::class, 1);
        Notification::assertSentToTimes($customer2, PreorderReleasedNotification::class, 1);

        Carbon::setTestNow();
    }

    public function test_cancelling_a_paid_waiting_order_tells_staff_to_refund_the_money(): void
    {
        $staff = StaffUser::factory()->create();
        $variant = BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '15.00', 'stock_quantity' => 0, 'allow_backorder' => true,
        ]);
        $this->addToCart($variant, 1);
        $order = Order::find($this->checkout(['payment_method' => 'khqr'], 'paid-cancel')->assertCreated()->json('data.id'));

        // The KHQR payment went through, so the money is with the shop.
        $order->payments()->update(['status' => PaymentStatus::Succeeded]);
        $order->update(['status' => OrderStatus::Paid]);

        $this->postJson("/api/v1/orders/{$order->id}/cancel", ['reason' => 'Too slow'])->assertOk();

        $this->assertTrue(
            $order->statusHistory()->where('note', 'like', '%refund the customer%')->exists(),
            'The order history must say the paid money has to be refunded.',
        );
        Notification::assertSentTo($staff, PaidOrderCancelledNotification::class, fn ($n) => $n->databaseType($staff) === 'paid_after_cancel'
            && $n->toArray($staff)['order_id'] === $order->id);
    }

    public function test_cancelling_an_unpaid_order_sends_no_refund_alert(): void
    {
        StaffUser::factory()->create();
        $variant = BookVariant::factory()->format(BookFormat::Paperback)->create(['price_usd' => '15.00', 'stock_quantity' => 3]);
        $this->addToCart($variant, 1);
        $order = Order::find($this->checkout([], 'unpaid-cancel')->assertCreated()->json('data.id'));

        $this->postJson("/api/v1/orders/{$order->id}/cancel")->assertOk();

        Notification::assertNotSentTo(StaffUser::all(), PaidOrderCancelledNotification::class);
        $this->assertFalse($order->statusHistory()->where('note', 'like', '%refund the customer%')->exists());
    }

    private function backorderBook(int $stock = 0): BookVariant
    {
        return BookVariant::factory()->format(BookFormat::Paperback)->create([
            'price_usd' => '10.00', 'stock_quantity' => $stock, 'allow_backorder' => true,
        ]);
    }

    public function test_staff_cannot_process_pending_khqr_or_ship_waiting_orders(): void
    {
        $this->addToCart($this->backorderBook());
        $id = $this->checkout()->assertCreated()->json('data.id');
        $order = Order::findOrFail($id);
        $staff = $this->staffToken(admin: true);
        $order->update(['payment_method' => 'khqr']);
        foreach (['processing', 'shipped'] as $target) {
            $this->asToken($staff)->getJson("/api/v1/staff/orders/$id")->assertOk()
                ->assertJsonPath('data.allowed_next_statuses', ['cancelled']);
            $this->asToken($staff)->postJson("/api/v1/staff/orders/$id/status", ['status' => $target])->assertUnprocessable();
            $this->asToken($staff)->postJson('/api/v1/staff/orders/bulk-status', ['ids' => [$id], 'status' => $target])
                ->assertOk()->assertJsonCount(0, 'data.updated')->assertJsonPath('data.failed.0.id', $id);
            $this->assertSame($order->status, $order->fresh()->status);
            $order->update(['status' => OrderStatus::Processing, 'payment_method' => 'cod']);
        }
    }

    public function test_cancelling_later_backorder_does_not_create_stock(): void
    {
        $book = $this->backorderBook();
        $this->addToCart($book);
        $this->staffToken(admin: true);
        $first = $this->checkout()->assertCreated()->json('data.id');
        $this->addToCart($book);
        $second = $this->checkout([], 'later-order-cancel')->assertCreated()->json('data.id');
        $this->postJson("/api/v1/orders/$second/cancel")->assertOk();
        $this->assertTrue(Order::findOrFail($first)->is_waiting_stock);
        $this->assertSame(-1, $book->fresh()->stock_quantity);
        Notification::assertNotSentTo(StaffUser::all(), OrderReadyToShipNotification::class);
    }

    public function test_partial_shortage_and_fifo_across_two_books(): void
    {
        $a = $this->backorderBook(1);
        $b = $this->backorderBook();
        $this->addToCart($a, 2);
        $this->addToCart($b);
        $first = Order::findOrFail($this->checkout()->assertCreated()->json('data.id'));
        $this->assertTrue($first->items()->where('book_variant_id', $a->id)->firstOrFail()->is_backorder);
        $this->addToCart($a);
        $this->addToCart($b);
        $second = Order::findOrFail($this->checkout([], 'later-mixed-order')->assertCreated()->json('data.id'));
        $allocation = app(PreorderAllocationService::class);
        $b->increment('stock_quantity');
        $allocation->allocateForVariant($b);
        $this->assertTrue($first->fresh()->is_waiting_stock);
        $a->increment('stock_quantity');
        $allocation->allocateForVariant($a);
        $this->assertFalse($first->fresh()->is_waiting_stock);
        $this->assertTrue($second->fresh()->is_waiting_stock);
    }

    public function test_recently_released_regular_item_does_not_trigger_release_notice(): void
    {
        $book = $this->backorderBook(2);
        $book->update(['release_date' => today()->subDay()]);
        $this->addToCart($book);
        $this->addToCart($this->backorderBook());
        $this->checkout()->assertCreated()->assertJsonPath('data.is_waiting_stock', true);
        $this->artisan('preorders:check-releases')->assertSuccessful();
        Notification::assertNotSentTo($this->customer, PreorderReleasedNotification::class);
    }
}
