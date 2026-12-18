<?php

namespace Tests\Feature\Telegram;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookVariant;

/** Finding books in the Telegram shop: helper answers and one photo card per physical book. */
class ShopBrowseTest extends TelegramShopTestCase
{
    /** @param array<int, array{0: string, 1: float, 2: int}> $variants format, price, stock */
    private function book(string $title, array $variants = [['paperback', 12, 5]], ?string $cover = 'https://cdn.bookly.test/c.jpg', ?string $author = null): Book
    {
        $book = Book::factory()->create(['status' => 'live', 'title' => $title, 'language' => 'English', 'description' => 'A story.']);
        foreach ($variants as [$format, $price, $stock]) {
            BookVariant::factory()->for($book)->create(['is_active' => true, 'format' => $format, 'price_usd' => $price, 'stock_quantity' => $stock, 'cover_image_url' => $cover]);
        }
        if ($author !== null) {
            $book->authors()->attach(Author::factory()->create(['name' => $author]));
        }

        return $book;
    }

    private function variant(Book $book, string $format): BookVariant
    {
        return $book->variants()->where('format', $format)->firstOrFail();
    }

    public function test_a_search_sends_one_photo_card_per_physical_book(): void
    {
        $dune = $this->book('Dune', [['paperback', 9.99, 4]], author: 'Frank Herbert');

        $this->message('dune')->assertNoContent();

        $photos = $this->sent('sendPhoto');
        $this->assertCount(1, $photos);
        $this->assertSame('https://cdn.bookly.test/c.jpg', $photos[0]['photo']);
        foreach (['Dune', 'Frank Herbert', '$9.99', __('telegram_shop.in_stock'), __('telegram_shop.formats.paperback')] as $part) {
            $this->assertStringContainsString($part, $photos[0]['caption']);
        }
        $this->assertSame(['add:'.$this->variant($dune, 'paperback')->id, 'like:'.$dune->id], $this->buttons($photos[0]['reply_markup'])->pluck('callback_data')->all());
    }

    public function test_ebook_only_books_are_not_shown(): void
    {
        $this->book('Manga Printed', [['paperback', 8, 3]]);
        $this->book('Manga Digital', [['ebook', 3, 0], ['audiobook', 4, 0]]);

        $this->message('manga')->assertNoContent();

        $captions = $this->sent('sendPhoto')->pluck('caption')->implode("\n");
        $this->assertStringContainsString('Manga Printed', $captions);
        $this->assertStringNotContainsString('Manga Digital', $captions);
    }

    public function test_the_cheapest_in_stock_physical_variant_is_offered(): void
    {
        $sold = $this->book('Atlas One', [['paperback', 12, 0], ['hardcover', 20, 3], ['ebook', 5, 0]]);
        $cheap = $this->book('Atlas Two', [['paperback', 9, 2], ['hardcover', 20, 2]]);

        $this->message('atlas')->assertNoContent();

        $data = $this->sent('sendPhoto')->flatMap(fn ($p) => $this->buttons($p['reply_markup'])->pluck('callback_data'));
        $this->assertContains('add:'.$this->variant($sold, 'hardcover')->id, $data);
        $this->assertContains('add:'.$this->variant($cheap, 'paperback')->id, $data);
    }

    public function test_an_out_of_stock_book_says_so(): void
    {
        $this->book('Rare Map', [['paperback', 12, 0]]);

        $this->message('rare map')->assertNoContent();

        $this->assertStringContainsString(__('telegram_shop.out_of_stock'), $this->sent('sendPhoto')->first()['caption']);
    }

    public function test_a_card_without_cover_is_sent_as_text(): void
    {
        $this->book('Plain Cover', cover: null);

        $this->message('plain cover')->assertNoContent();

        $this->assertCount(0, $this->sent('sendPhoto'));
        $this->assertTrue($this->sent('sendMessage')->contains(fn ($m) => str_contains($m['text'], 'Plain Cover') && isset($m['reply_markup']['inline_keyboard'])));
    }

    public function test_a_refused_photo_falls_back_to_text(): void
    {
        $this->book('Broken Cover');
        $this->telegramAnswers(['sendPhoto' => 400]);

        $this->message('broken cover')->assertNoContent();

        $this->assertTrue($this->sent('sendMessage')->contains(fn ($m) => str_contains($m['text'], 'Broken Cover')));
    }

    public function test_follow_ups_use_the_chat_context(): void
    {
        $this->book('Dune', author: 'Frank Herbert');
        $this->book('Make It Stick');

        $this->message('who wrote dune')->assertNoContent();
        $this->message('who wrote it')->assertNoContent();

        $answers = $this->sent('sendMessage')->pluck('text')->filter(fn ($t) => str_contains($t, '“Dune” is by Frank Herbert'));
        $this->assertCount(2, $answers);
    }

    public function test_best_sellers_and_suggestion_buttons_ask_the_helper(): void
    {
        $this->book('Popular One');

        $this->message(__('telegram_shop.menu.best_sellers'))->assertNoContent();

        $more = $this->sent('sendMessage')->last();
        $suggestions = $this->buttons($more['reply_markup'])->pluck('callback_data');
        $this->assertNotEmpty($suggestions);
        $this->assertStringStartsWith('ask:', $suggestions[0]);

        $before = $this->sent('sendMessage')->count();
        $this->tap($suggestions[0])->assertNoContent();
        $this->assertGreaterThan($before, $this->sent('sendMessage')->count());
    }

    public function test_follow_up_buttons_never_offer_ebooks(): void
    {
        $this->book('Dune');

        $this->message('dune')->assertNoContent();

        $labels = $this->sent('sendMessage')->flatMap(fn ($m) => isset($m['reply_markup']) ? $this->buttons($m['reply_markup'])->pluck('text') : []);
        $this->assertNotContains(__('assistant.chips.ebooks_only'), $labels->all());
    }

    public function test_more_like_this_sends_related_books(): void
    {
        $hobbit = $this->book('The Hobbit', author: 'J.R.R. Tolkien');
        $this->book('The Silmarillion', author: 'J.R.R. Tolkien');
        Book::find($hobbit->id)->authors->first()->books()->attach(Book::where('title', 'The Silmarillion')->value('id'));

        $this->tap('like:'.$hobbit->id)->assertNoContent();

        $this->assertStringContainsString('The Hobbit', $this->sent('sendMessage')->first()['text']);
        $this->assertTrue($this->sent('sendPhoto')->contains(fn ($p) => str_contains($p['caption'], 'The Silmarillion')));
    }

    public function test_ebook_questions_point_to_the_website(): void
    {
        $this->book('Some Ebook', [['ebook', 3, 0]]);

        $this->message('do you have ebooks?')->assertNoContent();

        $notice = $this->sent('sendMessage')->first(fn ($m) => $m['text'] === __('telegram_shop.ebooks_on_website'));
        $this->assertNotNull($notice);
        $this->assertSame('https://bookly.test/books?has_ebook=1', $this->buttons($notice['reply_markup'])->first()['url']);
        $this->assertCount(0, $this->sent('sendPhoto'));
    }

    public function test_km_chat_gets_khmer_answers(): void
    {
        $this->book('Dune');

        $this->message('dune', from: ['language_code' => 'km'])->assertNoContent();

        $this->assertStringContainsString(__('telegram_shop.formats.paperback', [], 'km'), $this->sent('sendPhoto')->first()['caption']);
        $this->assertSame(__('assistant.books', [], 'km'), $this->sent('sendMessage')->first()['text']);
    }

    public function test_answers_with_a_page_link_get_a_website_button(): void
    {
        $this->message('how much is delivery?')->assertNoContent();

        $first = $this->sent('sendMessage')->first();
        $url = $this->buttons($first['reply_markup'] ?? null)->first()['url'] ?? null;
        $this->assertNotNull($url);
        $this->assertStringStartsWith('https://bookly.test/', $url);
    }
}
