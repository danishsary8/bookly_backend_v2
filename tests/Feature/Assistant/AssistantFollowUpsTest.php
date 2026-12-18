<?php

namespace Tests\Feature\Assistant;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Services\Assistant\BookQueryParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Follow-ups that point back ("who wrote it", "more by this author", "show more") and a few common shop asks. */
class AssistantFollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title, float $price = 12, array $attrs = [], int $stock = 5, string $format = 'paperback'): Book
    {
        $book = Book::factory()->create(array_merge(['status' => 'live', 'title' => $title, 'language' => 'English', 'description' => 'A story.'], $attrs));
        BookVariant::factory()->for($book)->create(['is_active' => true, 'stock_quantity' => $stock, 'price_usd' => $price, 'format' => $format]);

        return $book;
    }

    private function ask(string $question, ?array $context = null, string $locale = 'en'): array
    {
        $body = ['question' => $question] + ($context === null ? [] : ['context' => $context]);

        return $this->withHeader('Accept-Language', $locale)->postJson('/api/v1/assistant', $body)->assertOk()->json('data');
    }

    public function test_it_means_the_book_from_the_last_answer(): void
    {
        $dune = $this->book('Dune', 9.99, [], 0);
        $dune->authors()->attach(Author::factory()->create(['name' => 'Frank Herbert']));
        $this->book('Make It Stick');

        $first = $this->ask('how much is dune');
        $this->assertSame(['book_id' => $dune->id], $first['context']);

        $author = $this->ask('who wrote it?', $first['context']);
        $this->assertSame('book', $author['intent']);
        $this->assertSame([$dune->id], array_column($author['books'], 'id'));
        $this->assertStringContainsString('Frank Herbert', $author['text']);
        $this->assertSame(['book_id' => $dune->id], $author['context']);

        $this->assertSame(__('assistant.fact_out_of_stock', ['title' => 'Dune']), $this->ask('is it in stock', $first['context'])['text']);
        $this->assertStringContainsString('$9.99', $this->ask('how much does this book cost', $first['context'])['text']);
    }

    public function test_it_without_an_earlier_book_asks_which_book(): void
    {
        $this->book('Make It Stick');

        foreach (['who wrote it', 'is it in stock', 'how much is that one', 'books like this'] as $question) {
            $answer = $this->ask($question);
            $this->assertSame('clarify', $answer['intent'], $question);
            $this->assertSame([], $answer['books'], $question);
            $this->assertSame(__('assistant.which_book'), $answer['text'], $question);
        }
    }

    public function test_books_like_this_and_more_by_this_author_use_the_last_book(): void
    {
        $herbert = Author::factory()->create(['name' => 'Frank Herbert']);
        $dune = $this->book('Dune');
        $dune->authors()->attach($herbert);
        $messiah = $this->book('Dune Messiah');
        $messiah->authors()->attach($herbert);
        $context = ['book_id' => $dune->id];

        $similar = $this->ask('books like this', $context);
        $this->assertSame('similar', $similar['intent']);
        $this->assertSame('/books/'.$dune->id, $similar['link']);
        $this->assertSame(['book_id' => $dune->id], $similar['context']);

        $author = $this->ask('more by this author', $context);
        $this->assertSame('author', $author['intent']);
        $this->assertSame('/authors/'.$herbert->id, $author['link']);
        $this->assertEqualsCanonicalizing([$dune->id, $messiah->id], array_column($author['books'], 'id'));

        $this->assertSame('author', $this->ask('more by frank herbert')['intent']);
    }

    public function test_a_hidden_or_made_up_book_id_is_ignored(): void
    {
        $hidden = $this->book('Secret Draft', 5, ['status' => 'draft']);

        $this->assertSame('clarify', $this->ask('who wrote it', ['book_id' => $hidden->id])['intent']);
        $this->assertSame('clarify', $this->ask('who wrote it', ['book_id' => 'drop table'])['intent']);
        $this->assertSame('clarify', $this->ask('who wrote it', ['book_id' => 999999])['intent']);
    }

    public function test_show_more_pages_through_the_same_search(): void
    {
        $manga = Category::factory()->create(['name' => 'Manga', 'slug' => 'manga']);
        $ids = [];
        foreach (range(1, 7) as $n) {
            $book = $this->book("Manga Volume {$n}", 5 + $n);
            $book->categories()->attach($manga);
            $ids[] = $book->id;
        }

        $first = $this->ask('manga');
        $this->assertCount(5, $first['books']);
        $this->assertContains(__('assistant.chips.more'), $first['suggestions']);

        $second = $this->ask('show more', $first['context']);
        $this->assertSame('books', $second['intent']);
        $this->assertSame(2, $second['context']['filters']['page']);
        $this->assertCount(2, $second['books']);
        $this->assertEqualsCanonicalizing($ids, [...array_column($first['books'], 'id'), ...array_column($second['books'], 'id')]);
        $this->assertNotContains(__('assistant.chips.more'), $second['suggestions']);

        $third = $this->ask('more', $second['context']);
        $this->assertSame([], $third['books']);
        $this->assertSame(__('assistant.no_more'), $third['text']);
        $this->assertNull($third['notice']);

        $cheaper = $this->ask('cheaper ones', $second['context']);
        $this->assertArrayNotHasKey('page', $cheaper['context']['filters']);

        $khmer = $this->ask(__('assistant.chips.more', [], 'km'), $first['context'], 'km');
        $this->assertSame(2, $khmer['context']['filters']['page']);
    }

    public function test_the_page_in_the_context_is_kept_within_limits(): void
    {
        $this->assertSame(['page' => 3], BookQueryParser::sanitize(['page' => '3']));
        $this->assertSame([], BookQueryParser::sanitize(['page' => 500]));
        $this->assertSame([], BookQueryParser::sanitize(['page' => 0]));
    }

    public function test_cancelling_an_order_explains_how(): void
    {
        foreach (['cancel my order', 'how do i cancel an order?', 'can I cancel my order'] as $question) {
            $answer = $this->ask($question);
            $this->assertSame('cancel_order', $answer['intent'], $question);
            $this->assertSame('/account/orders', $answer['link']);
        }
    }

    public function test_asking_for_a_person_offers_the_handoff(): void
    {
        foreach (['talk to a human', 'I want to speak to someone', 'real person please', 'customer service'] as $question) {
            $answer = $this->ask($question);
            $this->assertSame('handoff', $answer['intent'], $question);
            $this->assertTrue($answer['handoff'], $question);
        }
        $this->assertDatabaseCount('assistant_unanswered', 0);
    }

    public function test_are_ebooks_available_lists_ebooks(): void
    {
        $ebook = $this->book('Digital Book', 4, [], 5, 'ebook');
        $this->book('Paper Only');

        $answer = $this->ask('are ebooks available?');

        $this->assertSame('books', $answer['intent']);
        $this->assertSame(1, $answer['context']['filters']['has_ebook']);
        $this->assertSame([$ebook->id], array_column($answer['books'], 'id'));
        $this->assertSame('ebook', $this->ask('how do i read ebooks on my phone')['intent']);
    }

    public function test_is_the_shop_open_gives_the_opening_hours(): void
    {
        foreach (['is the shop open?', 'are you open today', 'what are your opening hours'] as $question) {
            $this->assertSame('contact', $this->ask($question)['intent'], $question);
        }
    }

    public function test_tell_me_more_shows_the_last_book(): void
    {
        $dune = $this->book('Dune');
        $this->book('Tell Me More Stories');
        $first = $this->ask('who wrote dune');

        foreach (['tell me more', 'tell me more about it', 'more about this book', 'more details'] as $question) {
            $answer = $this->ask($question, $first['context']);
            $this->assertSame('book', $answer['intent'], $question);
            $this->assertSame([$dune->id], array_column($answer['books'], 'id'), $question);
            $this->assertSame('/books/'.$dune->id, $answer['link'], $question);
            $this->assertSame(__('assistant.fact_more', ['title' => 'Dune']), $answer['text'], $question);
        }
        $this->assertSame('clarify', $this->ask('tell me more about it')['intent']);
    }

    public function test_a_gift_for_someone_is_not_a_search_for_someone(): void
    {
        $this->book('Dune');

        foreach (['a gift for someone', 'gift for somebody'] as $question) {
            $answer = $this->ask($question);
            $this->assertSame('best_selling', $answer['context']['filters']['sort'], $question);
            $this->assertArrayNotHasKey('q', $answer['context']['filters'], $question);
        }
    }
}
