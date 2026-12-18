<?php

namespace Tests\Feature\Telegram;

use App\Models\Book;
use App\Models\BookVariant;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Services\Cart\CartService;
use Illuminate\Support\Facades\Notification;

/** Checkout in the Telegram shop: a saved address, the totals, then cash on delivery. */
class ShopCheckoutTest extends TelegramShopTestCase
{
    private Customer $customer;

    private CustomerAddress $home;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['shop.shipping_fees' => ['phnom_penh' => '1.50', 'provinces' => '3.00'], 'payments.khqr.enabled' => true]);
        $this->customer = Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en', 'telegram_order_updates' => false]);
        $this->home = CustomerAddress::factory()->for($this->customer)->create(['label' => 'Home', 'city' => 'Phnom Penh', 'is_default' => true]);
    }

    private function inCart(string $title, string $format = 'paperback', float $price = 10): BookVariant
    {
        $variant = BookVariant::factory()->for(Book::factory()->create(['status' => 'live', 'title' => $title]))
            ->create(['is_active' => true, 'format' => $format, 'price_usd' => $price, 'stock_quantity' => 5]);
        app(CartService::class)->add($this->customer, $variant->id, 1);

        return $variant;
    }

    private function callbacks(array $message): array
    {
        return $this->buttons($message['reply_markup'] ?? null)->pluck('callback_data')->filter()->values()->all();
    }

    /** Taps the address, then returns the Pay button the totals message offers for $method. */
    private function payButton(string $method): string
    {
        $this->tap('addr:'.$this->home->id);
        $data = $this->buttons($this->sent('sendMessage')->last()['reply_markup'])->pluck('callback_data')
            ->first(fn ($d) => is_string($d) && str_starts_with($d, 'pay:'.$method.':'));
        $this->assertNotNull($data, 'no '.$method.' button');

        return $data;
    }

    public function test_checkout_lists_saved_addresses(): void
    {
        $office = CustomerAddress::factory()->for($this->customer)->create(['label' => 'Office', 'is_default' => false]);
        $this->inCart('Dune');

        $this->tap('checkout')->assertNoContent();

        $message = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.choose_address'), $message['text']);
        $this->assertSame(['addr:'.$this->home->id, 'addr:'.$office->id], $this->callbacks($message));
        $this->assertSame('https://bookly.test/account/addresses', $this->buttons($message['reply_markup'])->pluck('url')->filter()->first());
    }

    public function test_no_address_points_to_the_website(): void
    {
        $this->home->delete();
        $this->inCart('Dune');

        $this->tap('checkout')->assertNoContent();

        $message = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.no_address'), $message['text']);
        $this->assertSame([], $this->callbacks($message));
        $this->assertSame('https://bookly.test/account/addresses', $this->buttons($message['reply_markup'])->pluck('url')->first());
    }

    public function test_choosing_an_address_shows_delivery_and_total(): void
    {
        $this->inCart('Dune', price: 10);

        $this->tap('addr:'.$this->home->id)->assertNoContent();

        $message = $this->sent('sendMessage')->last();
        foreach (['Home', '$10.00', '$1.50', '$11.50'] as $part) {
            $this->assertStringContainsString($part, $message['text']);
        }
        $this->assertSame(['pay:cod:'.$this->home->id.':1150', 'pay:khqr:'.$this->home->id.':1150'], $this->callbacks($message));
    }

    public function test_cash_on_delivery_places_a_telegram_order(): void
    {
        $this->inCart('Dune', price: 10);

        $this->tap($this->payButton('cod'), messageId: 555)->assertNoContent();

        $order = Order::where('customer_id', $this->customer->id)->sole();
        $this->assertSame('telegram', $order->source);
        $this->assertSame('cod', $order->payment_method->value);
        $this->assertSame('tg-'.self::CHAT.'-555', $order->idempotency_key);
        $this->assertSame(0, CartItem::count());
        $this->assertTrue($this->customer->fresh()->telegram_order_updates);
        $placed = $this->sent('sendMessage')->first(fn ($m) => str_contains($m['text'], $order->order_number));
        $this->assertNotNull($placed);
        $this->assertStringContainsString('Cash on delivery', $placed['text']);
    }

    public function test_tapping_pay_twice_places_one_order(): void
    {
        $this->inCart('Dune');

        $pay = $this->payButton('cod');
        $this->tap($pay, messageId: 555)->assertNoContent();
        $this->tap($pay, messageId: 555)->assertNoContent();

        $this->assertSame(1, Order::count());
        $order = Order::sole();
        $this->assertSame(__('telegram_shop.order_already', ['number' => $order->order_number]), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_cart_with_an_ebook_cannot_check_out_here(): void
    {
        $this->inCart('Dune');
        $ebook = $this->inCart('Emma', 'ebook', 5);

        $this->tap('checkout')->assertNoContent();

        $message = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.digital_in_cart'), $message['text']);
        $this->assertSame(['rmdigital'], $this->callbacks($message));
        $this->assertSame('https://bookly.test/checkout', $this->buttons($message['reply_markup'])->pluck('url')->filter()->first());

        $this->tap('pay:cod:'.$this->home->id.':1650')->assertNoContent();
        $this->assertSame(0, Order::count());

        $this->tap('rmdigital')->assertNoContent();
        $this->assertFalse(CartItem::where('book_variant_id', $ebook->id)->exists());
        $this->assertSame(1, CartItem::count());
    }

    public function test_khqr_button_hidden_when_khqr_is_off(): void
    {
        config(['payments.khqr.enabled' => false]);
        $this->inCart('Dune');

        $this->tap('addr:'.$this->home->id)->assertNoContent();

        $this->assertSame(['pay:cod:'.$this->home->id.':1150'], $this->callbacks($this->sent('sendMessage')->last()));
    }

    public function test_another_customers_address_is_refused(): void
    {
        $theirs = CustomerAddress::factory()->create();
        $this->inCart('Dune');

        $this->tap('addr:'.$theirs->id)->assertNoContent();
        $this->tap('pay:cod:'.$theirs->id)->assertNoContent();

        $this->assertSame(0, Order::count());
        $this->assertSame(__('telegram_shop.address_gone'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_an_old_pay_button_does_not_place_a_changed_cart(): void
    {
        $this->inCart('Dune', price: 10);
        $this->tap('addr:'.$this->home->id)->assertNoContent();
        $oldPay = $this->callbacks($this->sent('sendMessage')->last())[0];
        $this->inCart('Emma', price: 20); // added later, here or on the website

        $this->tap($oldPay, messageId: 777)->assertNoContent();

        $this->assertSame(0, Order::count());
        $messages = $this->sent('sendMessage')->pluck('text');
        $this->assertContains(__('telegram_shop.cart_changed_since'), $messages->all());
        $this->assertStringContainsString('$31.50', $messages->last());
    }
}
