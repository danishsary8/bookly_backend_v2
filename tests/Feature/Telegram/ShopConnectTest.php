<?php

namespace Tests\Feature\Telegram;

use App\Models\Book;
use App\Models\BookVariant;
use App\Models\CartItem;
use App\Models\Customer;
use App\Notifications\AccountSecurityNotice;
use App\Services\Telegram\TelegramLinks;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/** Cart, checkout and orders need a Bookly account: the shopper connects it by sharing their Telegram number. */
class ShopConnectTest extends TelegramShopTestCase
{
    private function shareContact(?int $userId = null, string $phone = '85512345678', array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/telegram/webhook', ['update_id' => random_int(1, 999999), 'message' => [
            'message_id' => 12, 'date' => now()->timestamp,
            'chat' => ['id' => self::CHAT, 'type' => 'private'], 'from' => ['id' => self::CHAT, 'is_bot' => false, 'first_name' => 'Dara'],
            'contact' => ['phone_number' => $phone, 'first_name' => 'Dara', 'user_id' => $userId ?? self::CHAT],
            ...$extra,
        ]], $this->headers());
    }

    private function verified(array $attributes = []): Customer
    {
        return Customer::factory()->create(['phone_e164' => '+85512345678', 'phone_verified_at' => now(), ...$attributes]);
    }

    private function paperback(): BookVariant
    {
        return BookVariant::factory()->for(Book::factory()->create(['status' => 'live']))->create(['is_active' => true, 'format' => 'paperback', 'stock_quantity' => 5]);
    }

    public function test_cart_actions_ask_an_unlinked_chat_to_connect(): void
    {
        $variant = $this->paperback();

        $this->tap('add:'.$variant->id)->assertNoContent();
        $this->message(__('telegram_shop.menu.cart'))->assertNoContent();
        $this->message(__('telegram_shop.menu.orders'))->assertNoContent();

        $asks = $this->sent('sendMessage')->filter(fn ($m) => $m['text'] === __('telegram_shop.connect_prompt'));
        $this->assertCount(3, $asks);
        $button = $this->buttons($asks->first()['reply_markup'])->first();
        $this->assertTrue($button['request_contact']);
        $this->assertSame(0, CartItem::count());
    }

    public function test_sharing_a_verified_number_links_the_chat(): void
    {
        Notification::fake();
        $customer = $this->verified(['name' => 'Dara Sok']);
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact()->assertNoContent();

        $this->assertSame(self::CHAT, (int) $customer->fresh()->telegram_chat_id);
        $done = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.connected', ['name' => 'Dara Sok']), $done['text']);
        $this->assertArrayHasKey('keyboard', $done['reply_markup']); // the shop menu is back
        Notification::assertSentTo($customer, AccountSecurityNotice::class, fn ($n) => $n->key === 'telegram_shop');
    }

    public function test_someone_elses_contact_is_refused(): void
    {
        $customer = $this->verified();
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact(userId: 424242)->assertNoContent();

        $this->assertNull($customer->fresh()->telegram_chat_id);
        $this->assertSame(__('telegram_shop.own_number_only'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_an_unverified_or_unknown_number_gets_the_sign_up_link(): void
    {
        Customer::factory()->create(['phone_e164' => '+85512345678', 'phone_verified_at' => null]);
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact()->assertNoContent();

        $reply = $this->sent('sendMessage')->first(fn ($m) => $m['text'] === __('telegram_shop.no_account', ['phone' => PhoneNumber::display('+85512345678')]));
        $this->assertNotNull($reply);
        $this->assertSame('https://bookly.test/register', $this->buttons($reply['reply_markup'])->first()['url']);
        $this->assertSame(0, Customer::whereNotNull('telegram_chat_id')->count());
    }

    public function test_a_bad_website_address_still_gets_the_answer_through(): void
    {
        // SHOP_URL unset (or localhost) makes Telegram refuse a message with a link button; the text must still arrive.
        config(['shop.url' => 'http://localhost:5173']);
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact()->assertNoContent();

        $delivered = collect(Http::recorded())->filter(fn ($pair) => $pair[1]->json('ok') === true && str_ends_with($pair[0]->url(), '/sendMessage'))->map(fn ($pair) => $pair[0]->data()['text']);
        $this->assertSame(__('telegram_shop.no_account_signup', ['phone' => PhoneNumber::display('+85512345678')]), $delivered->last());
    }

    public function test_a_foreign_number_is_refused(): void
    {
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact(phone: '14155550100')->assertNoContent();

        $this->assertSame(__('telegram_shop.not_cambodian'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_deactivated_account_cannot_connect_or_shop(): void
    {
        $customer = $this->verified(['is_active' => false]);
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact()->assertNoContent();
        $this->assertNull($customer->fresh()->telegram_chat_id);
        $this->assertSame(__('telegram_shop.deactivated'), $this->sent('sendMessage')->last()['text']);

        // Linked earlier, deactivated since: treated as not linked.
        $customer->update(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT]);
        $this->message(__('telegram_shop.menu.cart'));
        $this->assertSame(__('telegram_shop.connect_prompt'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_contact_without_asking_first_keeps_the_old_expired_answer(): void
    {
        $this->verified();

        $this->shareContact()->assertOk()->assertJsonPath('text', fn (string $t) => str_contains($t, 'expired'));
        $this->assertSame(0, Customer::whereNotNull('telegram_chat_id')->count());
    }

    public function test_a_number_shared_as_a_reply_in_the_staff_chat_still_connects(): void
    {
        // Telegram sends the shared number as a reply to the bot's message; when the owner's own chat is also the
        // staff chat, the support-reply reader must not swallow it.
        config(['services.ops_alerts.staff_chat_id' => (string) self::CHAT]);
        $customer = $this->verified(['name' => 'Dara Sok']);
        $this->message(__('telegram_shop.menu.cart'));

        $this->shareContact(extra: ['reply_to_message' => ['message_id' => 55, 'text' => __('telegram_shop.connect_prompt')]])->assertNoContent();

        $this->assertSame(self::CHAT, (int) $customer->fresh()->telegram_shop_chat_id);
        $this->assertSame(__('telegram_shop.connected', ['name' => 'Dara Sok']), $this->sent('sendMessage')->last()['text']);
    }

    public function test_a_pending_website_link_still_wins_over_the_shop(): void
    {
        $customer = $this->verified();
        $this->message(__('telegram_shop.menu.cart'));
        $code = app(TelegramLinks::class)->create('login')['code'];
        $this->message("/start {$code}");

        $this->shareContact()->assertOk()->assertJsonPath('text', fn (string $t) => str_contains($t, 'signed in'));
        $this->assertSame(self::CHAT, (int) $customer->fresh()->telegram_chat_id);
    }

    public function test_a_chat_linked_only_for_order_updates_must_share_its_number_to_shop(): void
    {
        // The website's "order updates" link sets telegram_chat_id without proving the phone number.
        Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_order_updates' => true]);

        $this->message(__('telegram_shop.menu.cart'))->assertNoContent();
        $this->message(__('telegram_shop.menu.orders'))->assertNoContent();

        $this->assertSame([__('telegram_shop.connect_prompt'), __('telegram_shop.connect_prompt')], $this->sent('sendMessage')->pluck('text')->all());
    }

    public function test_connecting_takes_the_shop_link_from_another_account_on_this_chat(): void
    {
        $other = Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT]);
        $mine = $this->verified();
        $variant = $this->paperback();

        $this->tap('add:'.$variant->id); // shops as $other until this chat connects another account
        $this->message('/connect');
        $this->shareContact()->assertNoContent();
        $this->tap('add:'.$variant->id)->assertNoContent();

        $this->assertNull($other->fresh()->telegram_shop_chat_id);
        $this->assertSame(self::CHAT, (int) $mine->fresh()->telegram_shop_chat_id);
        $this->assertSame(1, CartItem::whereHas('cart', fn ($q) => $q->where('customer_id', $mine->id))->count());
    }
}
