<?php

namespace Tests\Feature\Telegram;

use App\Models\Customer;
use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramLinks;
use Illuminate\Support\Facades\Http;

class ShopMenuTest extends TelegramShopTestCase
{
    private const MENU = ['search', 'best_sellers', 'new_arrivals', 'cart', 'orders', 'ask'];

    public function test_start_without_code_shows_the_shop_menu(): void
    {
        $this->message('/start')->assertNoContent();

        $sent = $this->sent('sendMessage');
        $this->assertCount(1, $sent);
        $this->assertSame(self::CHAT, $sent[0]['chat_id']);
        $this->assertSame(__('telegram_shop.welcome'), $sent[0]['text']);
        $labels = $this->buttons($sent[0]['reply_markup'])->pluck('text')->all();
        $this->assertSame(array_map(fn ($k) => __("telegram_shop.menu.$k"), self::MENU), $labels);
        $this->assertTrue($sent[0]['reply_markup']['is_persistent']);
    }

    public function test_khmer_telegram_users_get_the_khmer_menu(): void
    {
        $this->message('/start', from: ['language_code' => 'km'])->assertNoContent();

        $sent = $this->sent('sendMessage')->first();
        $this->assertSame(__('telegram_shop.welcome', [], 'km'), $sent['text']);
        $this->assertSame(__('telegram_shop.menu.cart', [], 'km'), $this->buttons($sent['reply_markup'])->pluck('text')[3]);
    }

    public function test_a_linked_customers_saved_language_wins(): void
    {
        Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'km']);

        $this->message('/start', from: ['language_code' => 'en'])->assertNoContent();

        $this->assertSame(__('telegram_shop.welcome', [], 'km'), $this->sent('sendMessage')->first()['text']);
    }

    public function test_the_same_update_is_handled_once(): void
    {
        $this->message('/menu', 41)->assertNoContent();
        $this->message('/menu', 41)->assertNoContent();

        $this->assertCount(1, $this->sent('sendMessage'));
    }

    public function test_button_taps_are_acknowledged(): void
    {
        $this->tap('nothing-known')->assertNoContent();

        $this->assertCount(1, $this->sent('answerCallbackQuery'));
    }

    public function test_a_failing_bot_api_still_answers_204(): void
    {
        $this->telegramAnswers(['sendMessage' => 500]);

        $this->message('/start')->assertNoContent();
        $this->tap('nothing-known')->assertNoContent();
        $this->assertCount(1, $this->sent('sendMessage')); // tried once, failed, no retry loop
    }

    public function test_search_and_ask_buttons_prompt_for_text(): void
    {
        $this->message(__('telegram_shop.menu.search'))->assertNoContent();
        $this->message(__('telegram_shop.menu.ask'))->assertNoContent();

        $this->assertSame([__('telegram_shop.search_prompt'), __('telegram_shop.ask_prompt')], $this->sent('sendMessage')->pluck('text')->all());
    }

    public function test_existing_start_code_flow_is_untouched(): void
    {
        $customer = Customer::factory()->create();
        $code = app(TelegramLinks::class)->create('order_updates', $customer->id)['code'];

        $this->message("/start {$code}")->assertOk()->assertJsonPath('method', 'sendMessage')
            ->assertJsonPath('text', fn (string $text) => str_contains($text, 'connected to Bookly order updates'));
        $this->assertSame(self::CHAT, (int) $customer->fresh()->telegram_chat_id);
        $this->assertCount(0, $this->sent('sendMessage'));
    }

    public function test_group_chats_and_bot_senders_are_ignored(): void
    {
        $this->postJson('/api/v1/telegram/webhook', ['update_id' => 5, 'message' => [
            'message_id' => 1, 'text' => 'hi', 'chat' => ['id' => -100, 'type' => 'group'], 'from' => ['id' => 9, 'is_bot' => false],
        ]], $this->headers())->assertNoContent();
        $this->assertCount(0, Http::recorded());
    }

    public function test_webhook_registration_asks_for_button_taps(): void
    {
        config(['app.url' => 'https://bookly-api.example.com']);

        app(TelegramBot::class)->registerWebhook();

        $this->assertSame(['message', 'callback_query'], $this->sent('setWebhook')->first()['allowed_updates']);
    }

    public function test_features_name_the_bot(): void
    {
        $this->getJson('/api/v1/shop/features')->assertOk()->assertJsonPath('data.telegram_bot', 'BooklyBot');

        config(['services.telegram_bot.token' => '']);
        $this->getJson('/api/v1/shop/features')->assertOk()->assertJsonPath('data.telegram_bot', null);
    }

    public function test_cart_and_orders_commands_work_like_the_menu_buttons(): void
    {
        $this->message('/cart')->assertNoContent();
        $this->message('/orders')->assertNoContent();

        // Not connected yet: both ask to connect, like the menu buttons do.
        $this->assertCount(2, $this->sent('sendMessage')->filter(fn ($m) => $m['text'] === __('telegram_shop.connect_prompt')));
    }

    public function test_the_webhook_command_also_lists_the_bot_commands_in_both_languages(): void
    {
        $this->artisan('telegram:webhook')->assertSuccessful();

        $lists = $this->sent('setMyCommands');
        $this->assertCount(2, $lists);
        $this->assertSame(['start', 'cart', 'orders', 'connect', 'help'], collect($lists->first()['commands'])->pluck('command')->all());
        $this->assertSame(['km'], $lists->pluck('language_code')->filter()->values()->all());
    }
}
