<?php

namespace Tests\Feature\Telegram;

use App\Models\Book;
use App\Models\BookVariant;
use App\Models\CartItem;
use App\Models\Customer;
use App\Services\Cart\CartService;

/** The cart in the Telegram shop is the customer's website cart. */
class ShopCartTest extends TelegramShopTestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customer = Customer::factory()->create(['telegram_chat_id' => self::CHAT, 'telegram_shop_chat_id' => self::CHAT, 'locale' => 'en']);
    }

    private function variant(string $title, string $format = 'paperback', float $price = 10, int $stock = 5): BookVariant
    {
        return BookVariant::factory()->for(Book::factory()->create(['status' => 'live', 'title' => $title]))
            ->create(['is_active' => true, 'format' => $format, 'price_usd' => $price, 'stock_quantity' => $stock]);
    }

    private function inCart(BookVariant $variant, int $quantity = 1): CartItem
    {
        app(CartService::class)->add($this->customer, $variant->id, $quantity);

        return CartItem::where('book_variant_id', $variant->id)->firstOrFail();
    }

    public function test_add_puts_the_variant_in_the_website_cart(): void
    {
        $variant = $this->variant('Dune');

        $this->tap('add:'.$variant->id)->assertNoContent();
        $this->tap('add:'.$variant->id)->assertNoContent();

        $this->assertSame(2, CartItem::where('book_variant_id', $variant->id)->value('quantity'));
        $added = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.added', ['title' => 'Dune']), $added['text']);
        $this->assertSame(['cart', 'checkout'], $this->buttons($added['reply_markup'])->pluck('callback_data')->all());
    }

    public function test_cart_shows_lines_and_subtotal(): void
    {
        $this->inCart($this->variant('Dune', price: 8.99));
        $this->inCart($this->variant('Emma', 'hardcover', 9.99), 2);

        $this->message(__('telegram_shop.menu.cart'))->assertNoContent();

        $cart = $this->sent('sendMessage')->last();
        foreach (['Dune', 'Emma', __('telegram_shop.formats.hardcover'), '× 2', '$19.98', '$28.97'] as $part) {
            $this->assertStringContainsString($part, $cart['text']);
        }
        $this->assertContains('checkout', $this->buttons($cart['reply_markup'])->pluck('callback_data')->all());
    }

    public function test_plus_minus_and_remove_edit_the_cart_message(): void
    {
        $item = $this->inCart($this->variant('Dune'));

        $this->tap('inc:'.$item->id, messageId: 321)->assertNoContent();
        $this->assertSame(2, $item->fresh()->quantity);
        $this->tap('dec:'.$item->id, messageId: 321)->assertNoContent();
        $this->assertSame(1, $item->fresh()->quantity);
        $this->tap('dec:'.$item->id, messageId: 321)->assertNoContent();
        $this->assertNull($item->fresh());

        $edits = $this->sent('editMessageText');
        $this->assertCount(3, $edits);
        $this->assertSame(321, $edits[0]['message_id']);
        $this->assertSame(__('telegram_shop.cart_empty'), $edits[2]['text']);
    }

    public function test_remove_takes_the_line_out(): void
    {
        $item = $this->inCart($this->variant('Dune'));
        $this->inCart($this->variant('Emma'));

        $this->tap('rm:'.$item->id)->assertNoContent();

        $this->assertNull($item->fresh());
        $this->assertStringNotContainsString('Dune', $this->sent('editMessageText')->last()['text']);
    }

    public function test_adding_a_digital_variant_is_refused(): void
    {
        $ebook = $this->variant('Digital Dune', 'ebook');

        $this->tap('add:'.$ebook->id)->assertNoContent();

        $this->assertSame(0, CartItem::count());
        $this->assertSame(__('telegram_shop.physical_only'), $this->sent('answerCallbackQuery')->last()['text']);
    }

    public function test_out_of_stock_errors_are_shown_as_a_toast(): void
    {
        $variant = $this->variant('Sold Out', stock: 0);

        $this->tap('add:'.$variant->id)->assertNoContent();

        $this->assertSame(0, CartItem::count());
        $this->assertNotEmpty($this->sent('answerCallbackQuery')->last()['text'] ?? null);
    }

    public function test_an_item_of_another_customer_cannot_be_changed(): void
    {
        $other = Customer::factory()->create();
        $variant = $this->variant('Theirs');
        app(CartService::class)->add($other, $variant->id, 1);
        $theirs = CartItem::firstOrFail();

        $this->tap('inc:'.$theirs->id)->assertNoContent();
        $this->tap('rm:'.$theirs->id)->assertNoContent();

        $this->assertSame(1, $theirs->fresh()->quantity);
        $this->assertSame(__('telegram_shop.cart_changed'), $this->sent('answerCallbackQuery')->last()['text']);
        $this->assertNotEmpty($this->sent('sendMessage')); // and the shopper's own cart is shown again, up to date
    }

    public function test_empty_cart_offers_best_sellers(): void
    {
        $this->message(__('telegram_shop.menu.cart'))->assertNoContent();

        $cart = $this->sent('sendMessage')->last();
        $this->assertSame(__('telegram_shop.cart_empty'), $cart['text']);
        $this->assertSame(['menu:best_sellers'], $this->buttons($cart['reply_markup'])->pluck('callback_data')->all());
    }

    public function test_an_ebook_already_in_the_cart_is_marked(): void
    {
        $this->inCart($this->variant('Digital Dune', 'ebook'));

        $this->message(__('telegram_shop.menu.cart'))->assertNoContent();

        $this->assertStringContainsString(__('telegram_shop.digital_line'), $this->sent('sendMessage')->last()['text']);
    }

    public function test_one_book_is_not_called_books(): void
    {
        $this->inCart($this->variant('Dune'));

        $this->message(__('telegram_shop.menu.cart'))->assertNoContent();

        $this->assertStringStartsWith('🛒 Your cart · 1 book'."\n", $this->sent('sendMessage')->last()['text']);
    }
}
