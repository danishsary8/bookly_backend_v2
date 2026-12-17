<?php

namespace Tests\Feature\Catalog;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Models\SearchQuery;
use App\Models\Series;
use App\Services\Catalog\SearchLog;
use App\Support\MaintenanceTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchSuggestTest extends TestCase
{
    use RefreshDatabase;

    private function book(array $attrs = []): Book
    {
        $book = Book::factory()->create(array_merge(['status' => 'live'], $attrs));
        BookVariant::factory()->for($book)->create(['is_active' => true, 'stock_quantity' => 5]);

        return $book;
    }

    private function suggest(string $q)
    {
        return $this->getJson('/api/v1/search/suggest?q='.urlencode($q))->assertOk();
    }

    public function test_suggest_groups_books_authors_categories_and_series(): void
    {
        $author = Author::factory()->create(['name' => 'J. R. R. Tolkien']);
        $series = Series::factory()->create(['name' => 'Tolkien Legendarium']);
        $hobbit = $this->book(['title' => 'The Hobbit', 'series_id' => $series->id]);
        $hobbit->authors()->attach($author);
        $category = Category::factory()->create(['name' => 'Tolkien Studies', 'slug' => 'tolkien-studies']);
        Category::factory()->create(['name' => 'Cooking', 'slug' => 'cooking']);
        $this->book(['title' => 'Unrelated Cookbook']);

        $data = $this->suggest('tolk')->json('data');

        $this->assertSame('tolk', $data['query']);
        $this->assertSame([$hobbit->id], array_column($data['books'], 'id'));
        $this->assertSame('The Hobbit', $data['books'][0]['title']);
        $this->assertSame([['id' => $author->id, 'name' => 'J. R. R. Tolkien', 'books_count' => 1]], $data['authors']);
        $this->assertSame([['id' => $category->id, 'name' => 'Tolkien Studies', 'slug' => 'tolkien-studies']], $data['categories']);
        $this->assertSame([['id' => $series->id, 'name' => 'Tolkien Legendarium']], $data['series']);
        $this->assertNull($data['did_you_mean']);
    }

    public function test_suggest_offers_did_you_mean_when_nothing_matches(): void
    {
        $this->book(['title' => 'Frankenstein']);

        $data = $this->suggest('frankenstien')->json('data');

        $this->assertSame('frankenstein', $data['did_you_mean']);
        $this->assertCount(1, $data['books']);
    }

    public function test_did_you_mean_keeps_words_that_were_right(): void
    {
        $author = Author::factory()->create(['name' => 'Arthur Conan Doyle']);
        $this->book(['title' => 'Sherlock Holmes Stories'])->authors()->attach($author);

        $data = $this->suggest('sherlok holmes')->json('data');

        $this->assertSame('sherlock holmes', $data['did_you_mean']);
    }

    public function test_empty_query_lists_trending_and_categories(): void
    {
        $book = $this->book(['title' => 'Harry Potter']);
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $ip) {
            app(SearchLog::class)->record('Harry  Potter', 1, $ip);
        }
        $fiction = Category::factory()->create(['name' => 'Fiction', 'slug' => 'fiction']);
        $book->categories()->attach($fiction);
        Category::factory()->create(['name' => 'Empty Shelf', 'slug' => 'empty-shelf']);

        $data = $this->suggest('')->json('data');

        $this->assertSame(['harry potter'], $data['trending']);
        $this->assertSame([], $data['books']);
        $this->assertSame([['id' => $fiction->id, 'name' => 'Fiction', 'slug' => 'fiction']], $data['categories']);
    }

    public function test_trending_needs_three_searches_that_found_books(): void
    {
        $log = app(SearchLog::class);
        $log->record('dune', 1, '10.0.0.1');
        $log->record('dune', 1, '10.0.0.2');
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $ip) {
            $log->record('nothing here', 0, $ip);
        }

        $this->assertSame([], $log->trending());
    }

    public function test_trending_forgets_searches_older_than_30_days(): void
    {
        $log = app(SearchLog::class);
        foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3'] as $ip) {
            $log->record('dune', 2, $ip);
        }
        $this->travel(31)->days();

        $this->assertSame([], $log->trending());
    }

    public function test_same_ip_counts_once_per_day(): void
    {
        $log = app(SearchLog::class);
        foreach (range(1, 5) as $_) {
            $log->record('dune', 1, '10.0.0.9');
        }

        $this->assertDatabaseHas('search_queries', ['term' => 'dune', 'searches' => 1]);
    }

    public function test_emails_and_phone_numbers_are_never_logged(): void
    {
        $log = app(SearchLog::class);
        $log->record('someone@example.com', 0, '10.0.0.1');
        $log->record('012 345 678', 0, '10.0.0.1');

        $this->assertDatabaseCount('search_queries', 0);
    }

    public function test_wildcards_and_punctuation_match_nothing(): void
    {
        $this->book(['title' => 'Anything']);
        Author::factory()->create(['name' => 'Any Author']);

        foreach (['%%', '__', '!!!'] as $q) {
            $data = $this->suggest($q)->json('data');
            $this->assertSame([], $data['books'], $q);
            $this->assertSame([], $data['authors'], $q);
            $this->assertSame([], $data['categories'], $q);
            $this->assertSame([], $data['series'], $q);
        }
    }

    public function test_khmer_query_matches_title_with_zero_width_spaces(): void
    {
        $book = $this->book(['title' => "រឿង\u{200B}ព្រេង\u{200B}ខ្មែរ"]);

        $data = $this->suggest('ព្រេងខ្មែរ')->json('data');

        $this->assertSame([$book->id], array_column($data['books'], 'id'));
    }

    public function test_hidden_books_and_their_only_author_are_never_suggested(): void
    {
        $author = Author::factory()->create(['name' => 'Secret Writer']);
        $this->book(['title' => 'Secret Draft', 'status' => 'draft'])->authors()->attach($author);

        $data = $this->suggest('secret')->json('data');

        $this->assertSame([], $data['books']);
        $this->assertSame([], $data['authors']);
    }

    public function test_book_search_page_one_is_logged_and_page_two_is_not(): void
    {
        $this->book(['title' => 'Dune']);

        $this->getJson('/api/v1/books?q=Dune')->assertOk();
        $this->getJson('/api/v1/books?q=dune+messiah&page=2')->assertOk();

        $this->assertDatabaseHas('search_queries', ['term' => 'dune', 'searches' => 1, 'last_results' => 1]);
        $this->assertDatabaseMissing('search_queries', ['term' => 'dune messiah']);
    }

    public function test_typing_in_the_suggest_box_is_not_logged(): void
    {
        $this->suggest('dun');

        $this->assertDatabaseCount('search_queries', 0);
    }

    public function test_prune_removes_terms_not_searched_for_180_days(): void
    {
        SearchQuery::create(['term' => 'old term', 'searches' => 40, 'last_results' => 2, 'last_searched_at' => now()->subDays(181)]);
        SearchQuery::create(['term' => 'recent term', 'searches' => 1, 'last_results' => 0, 'last_searched_at' => now()->subDays(179)]);

        $this->artisan('search:prune')->assertSuccessful();

        $this->assertSame(['recent term'], SearchQuery::pluck('term')->all());
    }

    public function test_prune_is_part_of_the_nightly_housekeeping(): void
    {
        $this->assertContains('search:prune', array_column(MaintenanceTasks::all(), 'command'));
    }
}
