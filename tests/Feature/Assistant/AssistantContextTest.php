<?php

namespace Tests\Feature\Assistant;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Services\Assistant\BookQueryParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AssistantContextTest extends TestCase
{
    use RefreshDatabase;

    private Category $manga;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manga = Category::factory()->create(['name' => 'Manga', 'slug' => 'manga']);
    }

    private function book(string $title, float $price = 12, array $attrs = [], string $format = 'paperback'): Book
    {
        $book = Book::factory()->create(array_merge(['status' => 'live', 'title' => $title, 'language' => 'English'], $attrs));
        BookVariant::factory()->for($book)->create(['is_active' => true, 'stock_quantity' => 5, 'price_usd' => $price, 'format' => $format]);

        return $book;
    }

    private function ask(string $question, ?array $context = null, string $locale = 'en'): array
    {
        $body = ['question' => $question] + ($context === null ? [] : ['context' => $context]);

        return $this->withHeader('Accept-Language', $locale)->postJson('/api/v1/assistant', $body)->assertOk()->json('data');
    }

    public function test_cheaper_ones_refines_the_last_book_search(): void
    {
        $pricey = $this->book('Pricey Manga', 20);
        $pricey->categories()->attach($this->manga);
        $cheap = $this->book('Cheap Manga', 6);
        $cheap->categories()->attach($this->manga);
        $this->book('Cheap Cookbook', 3);

        $first = $this->ask('manga under $25');
        $this->assertSame($this->manga->id, $first['context']['filters']['category_id']);
        $this->assertEqualsCanonicalizing([$pricey->id, $cheap->id], array_column($first['books'], 'id'));

        $second = $this->ask('cheaper ones', $first['context']);

        $this->assertSame('books', $second['intent']);
        $this->assertSame($this->manga->id, $second['context']['filters']['category_id']);
        $this->assertSame('17.49', $second['context']['filters']['max_price']);
        $this->assertSame([$cheap->id], array_column($second['books'], 'id'));
    }

    public function test_cheaper_without_an_earlier_price_means_under_ten_dollars(): void
    {
        $refined = app(BookQueryParser::class)->parseRefinement('cheaper', ['category_id' => $this->manga->id]);

        $this->assertSame(['category_id' => $this->manga->id, 'max_price' => '10.00'], $refined);
    }

    public function test_in_khmer_and_ebooks_only_add_filters_to_the_last_search(): void
    {
        $khmerEbook = $this->book('Khmer Manga', 5, ['language' => 'Khmer'], 'ebook');
        $khmerEbook->categories()->attach($this->manga);
        $this->book('English Manga', 5)->categories()->attach($this->manga);

        $khmer = $this->ask('in khmer', ['filters' => ['category_id' => $this->manga->id]]);
        $this->assertSame('Khmer', $khmer['context']['filters']['language']);
        $this->assertSame([$khmerEbook->id], array_column($khmer['books'], 'id'));

        $ebooks = $this->ask('ebooks only', $khmer['context']);
        $this->assertSame(1, $ebooks['context']['filters']['has_ebook']);
        $this->assertSame('Khmer', $ebooks['context']['filters']['language']);
    }

    public function test_a_new_topic_is_not_treated_as_a_refinement(): void
    {
        $answer = $this->ask('how do I return a book', ['filters' => ['category_id' => $this->manga->id]]);

        $this->assertSame('returns', $answer['intent']);
    }

    public function test_books_by_an_author_lists_only_their_books(): void
    {
        $author = Author::factory()->create(['name' => 'Jane Austen']);
        $emma = $this->book('Emma');
        $emma->authors()->attach($author);
        $this->book('Dracula');

        $answer = $this->ask('books by jane austen');

        $this->assertSame('author', $answer['intent']);
        $this->assertSame([$emma->id], array_column($answer['books'], 'id'));
        $this->assertSame('/authors/'.$author->id, $answer['link']);
        $this->assertSame(['author_id' => $author->id], $answer['context']['filters']);
    }

    public function test_books_like_a_title_return_related_books_not_the_book_itself(): void
    {
        $author = Author::factory()->create();
        $hobbit = $this->book('The Hobbit');
        $hobbit->authors()->attach($author);
        $silmarillion = $this->book('The Silmarillion');
        $silmarillion->authors()->attach($author);

        $answer = $this->ask('books like the hobbit');

        $this->assertSame('similar', $answer['intent']);
        $this->assertNotContains($hobbit->id, array_column($answer['books'], 'id'));
        $this->assertContains($silmarillion->id, array_column($answer['books'], 'id'));
        $this->assertSame('/books/'.$hobbit->id, $answer['link']);
        $this->assertStringContainsString('The Hobbit', $answer['text']);
    }

    public function test_a_misspelt_search_says_it_shows_similar_spellings(): void
    {
        $book = $this->book('Frankenstein');

        $answer = $this->ask('find frankenstien');

        $this->assertSame([$book->id], array_column($answer['books'], 'id'));
        $this->assertSame(__('assistant.notice_typo'), $answer['notice']);
    }

    public function test_nothing_matching_the_text_keeps_the_filters_and_says_so(): void
    {
        $manga = $this->book('Some Manga', 5);
        $manga->categories()->attach($this->manga);

        $answer = $this->ask('find zzqxv manga');

        $this->assertSame([$manga->id], array_column($answer['books'], 'id'));
        $this->assertSame(__('assistant.notice_broadened'), $answer['notice']);
    }

    public function test_a_forged_context_is_cleaned_not_an_error(): void
    {
        $this->book('Any Book', 5);

        $answer = $this->ask('cheaper', ['filters' => ['evil' => 1, 'max_price' => '1e99', 'category_id' => [1], 'q' => str_repeat('a', 500), 'sort' => 'drop table']]);

        $this->assertSame('books', $answer['intent']);
        $this->assertSame(['q', 'max_price'], array_keys($answer['context']['filters']));
        $this->assertSame(200, mb_strlen($answer['context']['filters']['q']));
        $this->assertSame('70000.00', $answer['context']['filters']['max_price']);

        $this->postJson('/api/v1/assistant', ['question' => 'cheaper', 'context' => 'not an object'])->assertOk();
    }

    public function test_every_answer_offers_follow_up_suggestions_in_the_shoppers_language(): void
    {
        $this->book('Any Book', 5);

        $greeting = $this->ask('hello');
        $this->assertNotEmpty($greeting['suggestions']);
        $this->assertLessThanOrEqual(4, count($greeting['suggestions']));

        $books = $this->ask('find books');
        $this->assertContains(__('assistant.chips.under_10'), $books['suggestions']);

        $unknown = $this->ask('purple elephant dance');
        $this->assertNotEmpty($unknown['suggestions']);

        $khmer = $this->ask('សួស្តី', locale: 'km');
        $this->assertContains(trans('assistant.chips.best_sellers', [], 'km'), $khmer['suggestions']);
    }

    public function test_each_suggestion_chip_is_understood_by_the_assistant(): void
    {
        $this->book('Any Book', 5);
        $expected = ['best_sellers' => 'books', 'new_arrivals' => 'books', 'delivery' => 'delivery', 'track_order' => 'order', 'under_10' => 'books', 'in_khmer' => 'books', 'ebooks_only' => 'books'];

        foreach (['en', 'km'] as $locale) {
            foreach ($expected as $chip => $intent) {
                $answer = $this->ask(trans("assistant.chips.{$chip}", [], $locale), ['filters' => ['sort' => 'newest']], $locale);
                $this->assertSame($intent, $answer['intent'], "{$locale} {$chip}");
            }
        }
    }

    public function test_a_bare_title_finds_the_book(): void
    {
        $dune = $this->book('Dune');
        $this->book('Emma');

        $answer = $this->ask('dune');

        $this->assertSame('books', $answer['intent']);
        $this->assertSame([$dune->id], array_column($answer['books'], 'id'));
        $this->assertSame('dune', $answer['context']['filters']['q']);
        $this->assertDatabaseCount('assistant_unanswered', 0);
    }

    public function test_a_misspelt_bare_title_finds_the_book_and_says_so(): void
    {
        $potter = $this->book('Harry Potter and the Chamber of Secrets');

        $answer = $this->ask('hary poter');

        $this->assertSame('books', $answer['intent']);
        $this->assertSame([$potter->id], array_column($answer['books'], 'id'));
        $this->assertSame(__('assistant.notice_typo'), $answer['notice']);
    }

    public function test_a_long_question_with_no_cue_is_still_unknown(): void
    {
        $this->book('Dune');

        $answer = $this->ask('my cousin says the dune paperback smells odd and the cover is bent');

        $this->assertSame('unknown', $answer['intent']);
    }

    public function test_gibberish_stays_unknown(): void
    {
        $this->book('Dune');

        $this->assertSame('unknown', $this->ask('qwxz')['intent']);
    }

    public function test_a_chatty_question_made_of_common_words_is_not_a_title_search(): void
    {
        $this->book('Justice: What Is the Right Thing to Do?');
        $this->book('This Is Your Brain on Music');

        $this->assertSame('unknown', $this->ask('what can you do')['intent']);
        $this->assertSame('unknown', $this->ask('are you there?')['intent']);
    }

    public function test_a_refinement_with_no_matches_says_so(): void
    {
        $this->book('English Manga', 6)->categories()->attach($this->manga);

        $answer = $this->ask('in khmer', ['filters' => ['category_id' => $this->manga->id]]);

        $this->assertSame([], $answer['books']);
        $this->assertSame(__('assistant.books_none'), $answer['text']);
        $this->assertNotSame(__('assistant.books_none'), 'assistant.books_none');
    }

    public function test_filler_words_are_not_searched_for(): void
    {
        $cooking = Category::factory()->create(['name' => 'Cooking', 'slug' => 'cooking']);
        $parser = app(BookQueryParser::class);

        $this->assertSame('hary poter', $parser->parse('books about hary poter')['q']);
        $this->assertSame('space', $parser->parse('i want a book about space')['q']);
        $this->assertSame('dinosaurs', $parser->parse('can you show me some books on dinosaurs?')['q']);
        $cookingFilters = $parser->parse('books on cooking');
        $this->assertSame($cooking->id, $cookingFilters['category_id']);
        $this->assertArrayNotHasKey('q', $cookingFilters);
        $this->assertSame('of mice and men', $parser->parse('find of mice and men')['q']);
    }

    public function test_books_about_a_misspelt_title_uses_the_similar_spelling(): void
    {
        $potter = $this->book('Harry Potter and the Chamber of Secrets');

        $answer = $this->ask('books about hary poter');

        $this->assertSame([$potter->id], array_column($answer['books'], 'id'));
        $this->assertSame(__('assistant.notice_typo'), $answer['notice']);
    }
}
