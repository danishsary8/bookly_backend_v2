<?php

namespace Tests\Feature\Assistant;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Services\Assistant\BookQueryParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Everyday shop questions: about one book (author, price, stock), for an age, cheapest, top rated, a gift. */
class AssistantBookQuestionsTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title, float $price = 12, array $attrs = [], int $stock = 5): Book
    {
        $book = Book::factory()->create(array_merge(['status' => 'live', 'title' => $title, 'language' => 'English', 'description' => 'A story.'], $attrs));
        BookVariant::factory()->for($book)->create(['is_active' => true, 'stock_quantity' => $stock, 'price_usd' => $price, 'format' => 'paperback']);

        return $book;
    }

    private function ask(string $question, ?array $context = null): array
    {
        $body = ['question' => $question] + ($context === null ? [] : ['context' => $context]);

        return $this->postJson('/api/v1/assistant', $body)->assertOk()->json('data');
    }

    public function test_the_parser_understands_cheap_top_rated_and_ages(): void
    {
        $fantasy = Category::factory()->create(['name' => 'Fantasy', 'slug' => 'fantasy']);
        $parser = app(BookQueryParser::class);

        $cheap = $parser->parse('cheap books');
        $this->assertSame('price_asc', $cheap['sort']);
        $this->assertArrayNotHasKey('q', $cheap);
        $this->assertSame(['per_page' => 5, 'category_id' => $fantasy->id, 'sort' => 'rating'], $parser->parse('top rated fantasy'));
        $this->assertSame(10, $parser->parse('books for a 10 year old')['age']);
        $this->assertArrayNotHasKey('q', $parser->parse('books for a 10 year old'));
        $this->assertSame(7, $parser->parse('something for my 7-year-old')['age']);
        $this->assertSame(12, $parser->parse('books age 12')['age']);
        $this->assertSame(8, $parser->parse('សៀវភៅ អាយុ ៨ ឆ្នាំ')['age']);
        $this->assertArrayNotHasKey('age', $parser->parse('books for a 40 year old'));
    }

    public function test_the_context_keeps_age_and_the_new_sorts_and_nothing_unsafe(): void
    {
        $this->assertSame(['sort' => 'rating', 'age' => 9], BookQueryParser::sanitize(['sort' => 'rating', 'age' => '9']));
        $this->assertSame(['sort' => 'price_asc'], BookQueryParser::sanitize(['sort' => 'price_asc', 'age' => 40]));
        $this->assertSame([], BookQueryParser::sanitize(['sort' => 'drop table', 'age' => -1]));
    }

    public function test_books_for_an_age_use_the_age_filter(): void
    {
        $kids = $this->book('The Little Bear', 6, ['age_min' => 8, 'age_max' => 12]);
        $this->book('Grown-up Novel', 9);
        $this->book('Toddler Board Book', 4, ['age_min' => 0, 'age_max' => 3]);

        $answer = $this->ask('books for a 10 year old');

        $this->assertSame('books', $answer['intent']);
        $this->assertSame([$kids->id], array_column($answer['books'], 'id'));
        $this->assertSame(10, $answer['context']['filters']['age']);
        $this->assertNull($answer['notice']);
    }

    public function test_top_rated_ones_refines_the_last_search(): void
    {
        $manga = Category::factory()->create(['name' => 'Manga', 'slug' => 'manga']);

        $answer = $this->ask('top rated ones', ['filters' => ['category_id' => $manga->id]]);

        $this->assertSame(['category_id' => $manga->id, 'sort' => 'rating'], $answer['context']['filters']);
    }

    public function test_something_to_read_and_a_gift_show_best_sellers(): void
    {
        $this->book('Popular Book');

        $read = $this->ask('something to read');
        $this->assertSame('books', $read['intent']);
        $this->assertSame('best_selling', $read['context']['filters']['sort']);
        $this->assertNull($read['notice']);

        $gift = $this->ask('gift for my mom');
        $this->assertSame('books', $gift['intent']);
        $this->assertSame('best_selling', $gift['context']['filters']['sort']);
        $this->assertSame(__('assistant.gift'), $gift['text']);
    }

    public function test_who_wrote_a_book(): void
    {
        $dune = $this->book('Dune', 9.99);
        $dune->authors()->attach(Author::factory()->create(['name' => 'Frank Herbert']));

        $answer = $this->ask('who wrote dune?');

        $this->assertSame('book', $answer['intent']);
        $this->assertSame([$dune->id], array_column($answer['books'], 'id'));
        $this->assertStringContainsString('Frank Herbert', $answer['text']);
        $this->assertSame('/books/'.$dune->id, $answer['link']);
    }

    public function test_the_price_of_a_book_even_misspelt(): void
    {
        $hobbit = $this->book('The Hobbit', 9.99);

        $this->assertStringContainsString('$9.99', $this->ask('how much is the hobbit')['text']);
        $answer = $this->ask('price of the hobit');
        $this->assertSame([$hobbit->id], array_column($answer['books'], 'id'));
        $this->assertStringContainsString('$9.99', $answer['text']);
    }

    public function test_whether_a_book_is_in_stock(): void
    {
        $this->book('Dune');
        $this->book('Emma', 5, [], 0);

        $this->assertSame(__('assistant.fact_in_stock', ['title' => 'Dune']), $this->ask('is dune in stock')['text']);
        $this->assertSame(__('assistant.fact_out_of_stock', ['title' => 'Emma']), $this->ask('do you have emma in stock?')['text']);
    }

    public function test_a_question_about_a_book_we_do_not_have_is_not_made_up(): void
    {
        $this->book('Dune');

        $answer = $this->ask('who wrote zzqxv');

        $this->assertNotSame('book', $answer['intent']);
        $this->assertSame([], $answer['books'] ?? []);
    }

    public function test_a_fact_is_only_given_when_the_title_really_matches(): void
    {
        $this->book('The Psychology of Money', 12, ['description' => 'About money and the month ahead.']);
        $this->book('Home Delivery Recipes', 8, ['description' => 'Fast delivery meals.']);

        $this->assertNotSame('book', $this->ask('who is the author of the month')['intent']);
        $this->assertSame('delivery', $this->ask('is delivery available')['intent']);
        $this->assertSame('book', $this->ask('who wrote the psychology of mony')['intent']);
    }
}
