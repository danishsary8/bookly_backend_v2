<?php

namespace Tests\Feature\Catalog;

use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Shop words people type that are not in any title: a broad category, or a common short form. */
class SearchSynonymsTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $title, ?Category $category = null): Book
    {
        $book = Book::factory()->create(['title' => $title, 'description' => 'A book.', 'status' => 'live']);
        BookVariant::factory()->for($book)->create(['is_active' => true, 'stock_quantity' => 3]);
        if ($category) {
            $book->categories()->attach($category);
        }

        return $book;
    }

    private function ids(string $q): array
    {
        $res = $this->getJson('/api/v1/books?q='.urlencode($q))->assertOk();
        $this->assertFalse((bool) $res->json('search.typo_tolerant'), "'{$q}' should match without typo tolerance");

        return collect($res->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function test_a_top_level_category_name_finds_books_in_its_subcategories(): void
    {
        $kids = Category::factory()->create(['name' => 'Kids', 'slug' => 'kids']);
        $picture = Category::factory()->create(['name' => 'Picture books', 'slug' => 'picture-books', 'parent_id' => $kids->id]);
        $selfHelp = Category::factory()->create(['name' => 'Self-help & growth', 'slug' => 'self-help']);
        $habits = Category::factory()->create(['name' => 'Self-improvement', 'slug' => 'self-improvement', 'parent_id' => $selfHelp->id]);
        $bear = $this->book('The Little Bear', $picture);
        $habit = $this->book('Atomic Habits', $habits);
        $this->book('Unrelated Novel');

        $this->assertSame([$bear->id], $this->ids('kids'));
        $this->assertSame([$habit->id], $this->ids('self help'));
    }

    public function test_common_short_forms_find_the_category(): void
    {
        $scifi = Category::factory()->create(['name' => 'Science fiction', 'slug' => 'science-fiction']);
        $kids = Category::factory()->create(['name' => 'Kids', 'slug' => 'kids']);
        $ya = Category::factory()->create(['name' => 'Young adult', 'slug' => 'young-adult']);
        $dune = $this->book('Dune', $scifi);
        $bear = $this->book('The Little Bear', $kids);
        $hunger = $this->book('The Hunger Games', $ya);
        $this->book('Unrelated Novel');

        $this->assertSame([$dune->id], $this->ids('scifi'));
        $this->assertSame([$dune->id], $this->ids('sci-fi books'));
        $this->assertSame([$bear->id], $this->ids('children'));
        $this->assertSame([$bear->id], $this->ids("children's books"));
        $this->assertSame([$hunger->id], $this->ids('ya'));
    }

    public function test_a_title_with_the_word_itself_still_matches(): void
    {
        $title = $this->book('Children of Time');

        $this->assertSame([$title->id], $this->ids('children of time'));
    }
}
