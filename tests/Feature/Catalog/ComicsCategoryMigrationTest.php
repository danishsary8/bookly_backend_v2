<?php

namespace Tests\Feature\Catalog;

use App\Models\Book;
use App\Models\Category;
use App\Models\Offer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ComicsCategoryMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_merges_comics_without_expanding_brand_specific_offers(): void
    {
        $parent = Category::firstOrCreate(['slug' => 'comics-manga'], ['name' => 'Comics & manga']);
        $comics = Category::firstOrCreate(['slug' => 'comics'], ['name' => 'Comics', 'parent_id' => $parent->id]);
        $marvel = Category::factory()->create(['slug' => 'marvel', 'parent_id' => $parent->id]);
        $dc = Category::factory()->create(['slug' => 'dc-comics', 'parent_id' => $parent->id]);
        $manga = Category::firstOrCreate(['slug' => 'manga'], ['name' => 'Manga', 'parent_id' => $parent->id]);

        $marvelBook = Book::factory()->create();
        $dcBook = Book::factory()->create();
        $mangaBook = Book::factory()->create();
        $marvelBook->categories()->attach([$marvel->id, $comics->id]);
        $dcBook->categories()->attach($dc->id);
        $mangaBook->categories()->attach($manga->id);
        $offer = Offer::factory()->create();
        DB::table('offer_targets')->insert(['offer_id' => $offer->id, 'category_id' => $marvel->id]);

        $migration = require database_path('migrations/2026_12_26_110000_consolidate_comics_categories.php');
        $migration->up();
        $migration->up();

        $this->assertEqualsCanonicalizing([$marvelBook->id, $dcBook->id], $comics->books()->pluck('books.id')->all());
        $this->assertSoftDeleted($marvel);
        $this->assertSoftDeleted($dc);
        $this->assertDatabaseHas('book_categories', ['book_id' => $mangaBook->id, 'category_id' => $manga->id]);
        $this->assertDatabaseHas('offer_targets', ['offer_id' => $offer->id, 'book_id' => $marvelBook->id, 'category_id' => null]);
        $this->assertDatabaseMissing('offer_targets', ['offer_id' => $offer->id, 'book_id' => $dcBook->id]);
        $this->assertDatabaseMissing('offer_targets', ['offer_id' => $offer->id, 'category_id' => $marvel->id]);
    }
}
