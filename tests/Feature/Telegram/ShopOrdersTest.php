<?php

namespace Tests\Feature\Telegram;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;

/** "My orders" in the Telegram shop: the latest orders, each with a link to its page on the website. */
class ShopOrdersTest extends TelegramShopTestCase
{
    public function test_my_orders_lists_the_latest_five(): void
    {
        $customer = Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en']);
        $orders = collect(range(1, 6))->map(fn (int $n) => Order::factory()->for($customer)->create([
            'order_number' => 'ORD-20261218-00'.$n, 'placed_at' => now()->subDays(10 - $n), 'total_amount' => '1'.$n.'.00', 'status' => OrderStatus::Shipped,
        ]));
        Order::factory()->create(['order_number' => 'ORD-SOMEONE-ELSE']);

        $this->message(__('telegram_shop.menu.orders'))->assertNoContent();

        $message = $this->sent('sendMessage')->last();
        foreach (['ORD-20261218-006', 'ORD-20261218-002', '$16.00', __('assistant.statuses.shipped')] as $part) {
            $this->assertStringContainsString($part, $message['text']);
        }
        $this->assertStringNotContainsString('ORD-20261218-001', $message['text']);
        $this->assertStringNotContainsString('ORD-SOMEONE-ELSE', $message['text']);
        $urls = $this->buttons($message['reply_markup'])->pluck('url')->all();
        $this->assertCount(5, $urls);
        $this->assertSame('https://bookly.test/account/orders/'.$orders[5]->id, $urls[0]);
    }

    public function test_my_orders_needs_a_linked_account(): void
    {
        $this->message(__('telegram_shop.menu.orders'))->assertNoContent();

        $this->assertSame(__('telegram_shop.connect_prompt'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_no_orders_says_so(): void
    {
        Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en']);

        $this->message(__('telegram_shop.menu.orders'))->assertNoContent();

        $this->assertSame(__('telegram_shop.no_orders'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_an_unpaid_khqr_order_can_show_its_qr_again(): void
    {
        $customer = Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en']);
        $order = Order::factory()->for($customer)->create(['payment_method' => 'khqr', 'status' => OrderStatus::Pending, 'placed_at' => now()]);

        $this->message(__('telegram_shop.menu.orders'))->assertNoContent();

        $this->assertContains('qr:'.$order->id, $this->buttons($this->sent('sendMessage')->last()['reply_markup'])->pluck('callback_data')->filter()->all());
    }
}
