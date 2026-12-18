<?php

namespace Tests\Feature\Telegram;

use App\Models\Customer;
use App\Support\PhoneNumber;
use Illuminate\Testing\TestResponse;

/** No Bookly account has the shared number: the shopper can make one right in the bot (Telegram proved the number). */
class ShopSignUpTest extends TelegramShopTestCase
{
    private function shareContact(string $phone = '85512345678'): TestResponse
    {
        return $this->postJson('/api/v1/telegram/webhook', ['update_id' => random_int(1, 999999), 'message' => [
            'message_id' => 12, 'date' => now()->timestamp,
            'chat' => ['id' => self::CHAT, 'type' => 'private'], 'from' => ['id' => self::CHAT, 'is_bot' => false, 'first_name' => 'Dara'],
            'contact' => ['phone_number' => $phone, 'first_name' => 'Dara', 'user_id' => self::CHAT],
        ]], $this->headers());
    }

    public function test_an_unknown_number_is_offered_an_account_in_the_bot(): void
    {
        $this->message(__('telegram_shop.menu.cart'));
        $this->shareContact()->assertNoContent();

        $reply = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.no_account_signup', ['phone' => PhoneNumber::display('+85512345678')]), $reply['text']);
        $this->assertContains('signup', $this->buttons($reply['reply_markup'])->pluck('callback_data')->all());
        $this->assertSame(0, Customer::count()); // nothing is made until the shopper taps
    }

    public function test_tapping_create_makes_a_phone_only_account_and_connects_the_chat(): void
    {
        $this->message(__('telegram_shop.menu.cart'));
        $this->shareContact();

        $this->tap('signup', from: ['first_name' => 'Dara', 'last_name' => 'Sok'])->assertNoContent();

        $customer = Customer::sole();
        $this->assertSame('Dara Sok', $customer->name);
        $this->assertNull($customer->email);
        $this->assertSame('+85512345678', $customer->phone_e164);
        $this->assertNotNull($customer->phone_verified_at);
        $this->assertSame(self::CHAT, (int) $customer->telegram_shop_chat_id);
        $this->assertSame(__('telegram_shop.signed_up', ['name' => 'Dara Sok']), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_second_tap_does_not_make_a_second_account(): void
    {
        $this->message(__('telegram_shop.menu.cart'));
        $this->shareContact();

        $this->tap('signup');
        $this->tap('signup');

        $this->assertSame(1, Customer::count());
    }

    public function test_create_without_a_shared_number_asks_for_it(): void
    {
        $this->tap('signup')->assertNoContent();

        $this->assertSame(0, Customer::count());
        $this->assertSame(__('telegram_shop.connect_prompt'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_number_held_by_an_unfinished_sign_up_keeps_the_website_link(): void
    {
        Customer::factory()->create(['phone_e164' => '+85512345678', 'phone_verified_at' => null]);
        $this->message(__('telegram_shop.menu.cart'));
        $this->shareContact();

        $this->tap('signup');

        $this->assertSame(1, Customer::count());
        $this->assertNull(Customer::sole()->telegram_shop_chat_id);
    }
}
