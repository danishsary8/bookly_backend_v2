<?php

namespace Tests\Feature\Catalog;

use App\Enums\OrderStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Series;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RelatedReasonsTest extends TestCase
{
    use RefreshDatabase;

    private function book(array $attrs = []): Book
    {
        $book = Book::factory()->create(array_merge(['status' => 'live', 'language' => 'English'], $attrs));
        BookVariant::factory()->for($book)->create(['is_active' => true, 'stock_quantity' => 5]);

        return $book;
    }

    /** @return array<int, string> book id => reason */
    private function reasons(Book $target): array
    {
        $items = $this->getJson("/api/v1/books/{$target->id}/related?limit=12")->assertOk()->json('data');

        return collect($items)->mapWithKeys(fn ($item) => [$item['id'] => $item['recommendation_reason'] ?? null])->all();
    }

    public function test_next_book_in_the_series_says_series(): void
    {
        $series = Series::factory()->create();
        $one = $this->book(['series_id' => $series->id, 'series_order' => 1]);
        $two = $this->book(['series_id' => $series->id, 'series_order' => 2]);

        $this->assertSame('series', $this->reasons($one)[$two->id]);
    }

    public function test_books_bought_together_twice_say_also_bought(): void
    {
        $target = $this->book();
        $other = $this->book();
        $customer = Customer::factory()->create();
        foreach (range(1, 2) as $_) {
            $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => OrderStatus::Delivered]);
            OrderItem::factory()->create(['order_id' => $order->id, 'book_variant_id' => $target->variants()->first()->id]);
            OrderItem::factory()->create(['order_id' => $order->id, 'book_variant_id' => $other->variants()->first()->id]);
        }

        $this->assertSame('also_bought', $this->reasons($target)[$other->id]);
    }

    public function test_same_author_says_same_author(): void
    {
        $author = Author::factory()->create();
        $target = $this->book();
        $target->authors()->attach($author);
        $other = $this->book();
        $other->authors()->attach($author);

        $this->assertSame('same_author', $this->reasons($target)[$other->id]);
    }

    public function test_books_sharing_more_categories_rank_first_and_say_same_category(): void
    {
        [$fantasy, $adventure, $kids] = Category::factory()->count(3)->create()->all();
        $target = $this->book();
        $target->categories()->attach([$fantasy->id, $adventure->id, $kids->id]);
        $sharesOne = $this->book();
        $sharesOne->categories()->attach($fantasy->id);
        $sharesThree = $this->book();
        $sharesThree->categories()->attach([$fantasy->id, $adventure->id, $kids->id]);
        $sharesTwoOtherLanguage = $this->book(['language' => 'Khmer']);
        $sharesTwoOtherLanguage->categories()->attach([$fantasy->id, $adventure->id]);

        $reasons = $this->reasons($target);
        $ids = array_keys($reasons);

        $this->assertSame('same_category', $reasons[$sharesThree->id]);
        $this->assertSame('same_category', $reasons[$sharesOne->id]);
        $this->assertLessThan(array_search($sharesOne->id, $ids, true), array_search($sharesThree->id, $ids, true));
        $this->assertLessThan(array_search($sharesTwoOtherLanguage->id, $ids, true), array_search($sharesThree->id, $ids, true));
    }

    public function test_store_best_sellers_fill_the_row_and_say_popular(): void
    {
        $target = $this->book();
        $unrelated = $this->book();

        $this->assertSame('popular', $this->reasons($target)[$unrelated->id]);
    }
}
