<?php

namespace Tests\Feature\Telegram;

use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Services\Cart\CartService;
use Illuminate\Support\Facades\Notification;

/** A delivery address can be added in the bot: pick the province, type the street address, then pay. */
class ShopAddressTest extends TelegramShopTestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['shop.shipping_fees' => ['phnom_penh' => '1.50', 'provinces' => '3.00']]);
        $this->customer = Customer::factory()->create(['name' => 'Dara Sok', 'phone' => '012 345 678', 'telegram_chat_id' => self::CHAT,
            'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en', 'telegram_order_updates' => false]);
        $variant = BookVariant::factory()->for(Book::factory()->create(['status' => 'live', 'title' => 'Dune']))
            ->create(['is_active' => true, 'format' => 'paperback', 'price_usd' => 10, 'stock_quantity' => 5]);
        app(CartService::class)->add($this->customer, $variant->id, 1);
    }

    private function callbacks(array $message): array
    {
        return $this->buttons($message['reply_markup'] ?? null)->pluck('callback_data')->filter()->values()->all();
    }

    public function test_checkout_without_an_address_offers_to_add_one_here(): void
    {
        $this->tap('checkout')->assertNoContent();

        $message = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.no_address'), $message['text']);
        $this->assertContains('newaddr', $this->callbacks($message));
    }

    public function test_the_address_list_also_offers_a_new_address(): void
    {
        CustomerAddress::factory()->for($this->customer)->create(['city' => 'Phnom Penh']);

        $this->tap('checkout');

        $this->assertContains('newaddr', $this->callbacks($this->sent('sendMessage')->last()));
    }

    public function test_province_then_typed_address_saves_it_and_shows_the_totals(): void
    {
        $this->tap('newaddr')->assertNoContent();
        $provinces = $this->callbacks($this->sent('sendMessage')->last());
        $this->assertContains('prov:phnom_penh', $provinces);
        $this->assertCount(25, $provinces);

        $this->tap('prov:siem_reap');
        $this->assertSame(__('telegram_shop.address_prompt', ['province' => 'Siem Reap']), $this->sent('sendMessage')->last()['text']);

        $this->message('No. 12, Street 60, Sala Kamreuk')->assertNoContent();

        $address = CustomerAddress::sole();
        $this->assertSame('No. 12, Street 60, Sala Kamreuk', $address->address_line1);
        $this->assertSame('Siem Reap', $address->city);
        $this->assertSame('Cambodia', $address->country);
        $this->assertSame('Dara Sok', $address->recipient_name);
        $this->assertSame('012 345 678', $address->phone);
        $this->assertTrue((bool) $address->is_default);
        $totals = $this->sent('sendMessage')->last();
        $this->assertStringContainsString('$3.00', $totals['text']); // provinces delivery fee
        $this->assertNotEmpty(array_filter($this->callbacks($totals), fn ($d) => str_starts_with($d, 'pay:cod:'.$address->id.':')));
    }

    public function test_a_too_short_address_is_asked_again(): void
    {
        $this->tap('newaddr');
        $this->tap('prov:phnom_penh');

        $this->message('abc');

        $this->assertSame(0, CustomerAddress::count());
        $this->assertSame(__('telegram_shop.address_too_short'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_menu_button_while_typing_cancels_the_new_address(): void
    {
        $this->tap('newaddr');
        $this->tap('prov:phnom_penh');

        $this->message(__('telegram_shop.menu.orders'));
        $this->message('Some long street name here');

        $this->assertSame(0, CustomerAddress::count()); // the second message is a search again
    }

    public function test_an_unknown_province_is_ignored(): void
    {
        $this->tap('prov:atlantis');
        $this->message('No. 12, Street 60, Sala Kamreuk');

        $this->assertSame(0, CustomerAddress::count());
    }

    public function test_the_saved_address_limit_is_kept(): void
    {
        CustomerAddress::factory()->count(10)->for($this->customer)->create();

        $this->tap('newaddr');

        $this->assertSame(__('telegram_shop.address_limit'), $this->sent('sendMessage')->last()['text']);
    }
}
