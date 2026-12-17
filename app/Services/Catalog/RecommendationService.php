<?php

namespace App\Services\Catalog;

use App\Enums\BookFormat;
use App\Enums\OrderStatus;
use App\Models\Book;
use App\Models\BookEmbedding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecommendationService
{
    /** How many ids a book's cached list keeps (the most any caller can ask for). */
    public const CACHED_IDS = 12;

    private const VERSION_KEY = 'catalog:recommendations-version';

    /**
     * Retrieve recommended books for a specific book, filled up to $limit in this order: same series (next books
     * first), bought together, same category + author, same categories (best sellers first), same authors, store
     * best sellers. Never the book itself, no duplicates, in-stock and visible only.
     *
     * The full list (CACHED_IDS ids) is cached for an hour under the catalogue version, so any staff change to any
     * book starts fresh lists for every book. Stock and visibility are checked again on every read, so a book that
     * sold out or was hidden after the list was cached never shows; the result is then cut to $limit.
     *
     * @return list<int> Book IDs in order of relevance.
     */
    public function getRecommendedIdsForBook(Book $targetBook, int $limit = 6): array
    {
        return array_column($this->getRecommendationsForBook($targetBook, $limit), 'id');
    }

    /**
     * The related books for a book page, each with why it is there: series, similar (AI meaning), also_bought,
     * same_author, same_category or popular.
     *
     * @return list<array{id: int, reason: string}>
     */
    public function getRecommendationsForBook(Book $targetBook, int $limit = 6): array
    {
        $limit = max(1, min(self::CACHED_IDS, $limit));
        $key = 'books:'.$targetBook->id.':recommendations:v2:'.self::catalogVersion();

        $reasons = Cache::remember($key, 3600, fn () => $this->computeForBook($targetBook));
        $ids = array_slice($this->filterInStockAndVisibleIds(array_map('intval', array_keys($reasons))), 0, $limit);

        return array_map(fn (int $id) => ['id' => $id, 'reason' => $reasons[$id]], $ids);
    }

    /** The catalogue version used in the cache keys of the book lists. */
    public static function catalogVersion(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    /**
     * Staff changed a book (created, edited, deleted, restored, authors, categories or series): every cached book
     * list is now stale. Old entries are not deleted; nobody reads them again and they expire within the hour.
     */
    public static function catalogChanged(): void
    {
        Cache::forever(self::VERSION_KEY, self::catalogVersion() + 1);
    }

    /** @return array<int, string> book id => reason, best first (the first reason a book earns is kept) */
    private function computeForBook(Book $targetBook): array
    {
        $limit = self::CACHED_IDS;
        $found = [];
        $add = function (array $ids, string $reason) use (&$found, $limit) {
            foreach ($ids as $id) {
                if (count($found) >= $limit) {
                    return;
                }
                $found[(int) $id] ??= $reason;
            }
        };
        $exclude = fn () => array_merge([$targetBook->id], array_keys($found));
        $needed = fn () => $limit - count($found);

        // 0. Same series: the next books first, then the earlier ones
        if ($targetBook->series_id) {
            $add($this->querySeriesBookIds($targetBook->series_id, $targetBook->series_order, [$targetBook->id], $limit), 'series');
        }

        // 0.5. Similar books by meaning (up to 6 nearest books by vector cosine distance)
        if ($needed() > 0 && config('shop.ai_similar_enabled')) {
            $add($this->filterInStockAndVisibleIds($this->querySemanticSimilarBookIds($targetBook, $exclude(), 6)), 'similar');
        }

        // 1. Co-purchases in completed orders (>= 2 shared orders)
        if ($needed() > 0) {
            $add($this->filterInStockAndVisibleIds($this->queryCoPurchasedBookIds($targetBook->id)), 'also_bought');
        }

        $categoryIds = $targetBook->categories()->pluck('categories.id')->all();
        $authorIds = $targetBook->authors()->pluck('authors.id')->all();

        // 2. Same primary category AND same author (highest topical match)
        if ($needed() > 0 && ! empty($categoryIds) && ! empty($authorIds)) {
            $add($this->baseBuyableQuery()
                ->whereNotIn('books.id', $exclude())
                ->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $categoryIds))
                ->whereHas('authors', fn ($a) => $a->whereIn('authors.id', $authorIds))
                ->leftJoinSub($this->unitsSoldSubquery(), 'ca_sales', 'ca_sales.book_id', '=', 'books.id')
                ->orderByRaw('ca_sales.units_sold DESC NULLS LAST')
                ->orderByDesc('books.id')
                ->limit($needed())
                ->pluck('books.id')
                ->all(), 'same_author');
        }

        // 2.5. Closest content without AI: same language and at least 2 shared categories, most shared first.
        if ($needed() > 0 && count($categoryIds) >= 2) {
            $add($this->querySharedCategoryBookIds($targetBook, $categoryIds, $exclude(), $needed()), 'same_category');
        }

        // 3. Same categories (ordered by sales volume / rating)
        if ($needed() > 0 && ! empty($categoryIds)) {
            $add($this->queryCategoryBestSellers($categoryIds, $exclude(), $needed()), 'same_category');
        }

        // 4. Same author(s) (ordered by rating / recency)
        if ($needed() > 0 && ! empty($authorIds)) {
            $add($this->baseBuyableQuery()
                ->whereNotIn('books.id', $exclude())
                ->whereHas('authors', fn ($a) => $a->whereIn('authors.id', $authorIds))
                ->withAvg('approvedReviews as rating_avg', 'rating')
                ->orderByRaw('rating_avg DESC NULLS LAST')
                ->orderByDesc('books.id')
                ->limit($needed())
                ->pluck('books.id')
                ->all(), 'same_author');
        }

        // 5. Still short (few books, brand-new book): store best sellers fill the row up to the limit.
        if ($needed() > 0) {
            $add($this->queryPopularBookIds($exclude(), $needed()), 'popular');
        }

        return $found;
    }

    /**
     * Buyable books in the target's language sharing at least 2 of its categories, most shared categories first,
     * then best sellers.
     *
     * @param  list<int>  $categoryIds
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    private function querySharedCategoryBookIds(Book $targetBook, array $categoryIds, array $excludeIds, int $limit): array
    {
        $shared = DB::table('book_categories')
            ->select('book_id', DB::raw('COUNT(*) as shared'))
            ->whereIn('category_id', $categoryIds)
            ->groupBy('book_id')
            ->havingRaw('COUNT(*) >= 2');

        return $this->baseBuyableQuery()
            ->joinSub($shared, 'shared_categories', 'shared_categories.book_id', '=', 'books.id')
            ->whereNotIn('books.id', $excludeIds)
            ->when($targetBook->language, fn ($q, $language) => $q->where('books.language', $language))
            ->leftJoinSub($this->unitsSoldSubquery(), 'sc_sales', 'sc_sales.book_id', '=', 'books.id')
            ->orderByDesc('shared_categories.shared')
            ->orderByRaw('sc_sales.units_sold DESC NULLS LAST')
            ->orderByDesc('books.id')
            ->limit($limit)
            ->pluck('books.id')
            ->all();
    }

    /**
     * Retrieve recommendations based on the books in cart or recently viewed.
     *
     * @param  list<int>  $cartBookIds
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    public function getRecommendedIdsForCart(array $cartBookIds, array $excludeIds = [], int $limit = 6): array
    {
        $limit = max(1, min(12, $limit));
        $allExclude = array_values(array_unique(array_merge($cartBookIds, $excludeIds)));

        if (empty($cartBookIds)) {
            return $this->queryPopularBookIds($allExclude, $limit);
        }

        // 0. Next books of every series in the cart (then the earlier ones), taking turns between series
        $collected = collect($this->queryCartSeriesBookIds($cartBookIds, $allExclude, $limit));
        $allExclude = array_values(array_unique(array_merge($allExclude, $collected->all())));

        if ($collected->count() >= $limit) {
            return $collected->take($limit)->all();
        }

        // 1. Extract categories and authors of items in the cart
        $categoryIds = DB::table('book_categories')
            ->whereIn('book_id', $cartBookIds)
            ->pluck('category_id')
            ->unique()
            ->all();

        $authorIds = DB::table('book_authors')
            ->whereIn('book_id', $cartBookIds)
            ->pluck('author_id')
            ->unique()
            ->all();

        // 2. Complementary books from the same categories ordered by units sold
        if (! empty($categoryIds)) {
            $catMatches = $this->queryCategoryBestSellers($categoryIds, $allExclude, $limit - $collected->count());
            $collected = $collected->concat($catMatches)->unique()->values();
        }

        if ($collected->count() < $limit && ! empty($authorIds)) {
            $needed = $limit - $collected->count();
            $authorExclude = array_merge($allExclude, $collected->all());
            $authorMatches = $this->baseBuyableQuery()
                ->whereNotIn('books.id', $authorExclude)
                ->whereHas('authors', fn ($a) => $a->whereIn('authors.id', $authorIds))
                ->orderByDesc('books.id')
                ->limit($needed)
                ->pluck('books.id')
                ->all();

            $collected = $collected->concat($authorMatches)->unique()->values();
        }

        // 3. Fallback to store best sellers
        if ($collected->count() < $limit) {
            $needed = $limit - $collected->count();
            $popularExclude = array_merge($allExclude, $collected->all());
            $popular = $this->queryPopularBookIds($popularExclude, $needed);
            $collected = $collected->concat($popular)->unique()->values();
        }

        return $collected->take($limit)->all();
    }

    /**
     * Query top-rated and best-selling books across the entire catalog.
     *
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    public function queryPopularBookIds(array $excludeIds = [], int $limit = 6): array
    {
        return $this->baseBuyableQuery()
            ->when(! empty($excludeIds), fn ($q) => $q->whereNotIn('books.id', $excludeIds))
            ->leftJoinSub($this->unitsSoldSubquery(), 'sales', 'sales.book_id', '=', 'books.id')
            ->withAvg('approvedReviews as rating_avg', 'rating')
            ->orderByRaw('sales.units_sold DESC NULLS LAST')
            ->orderByRaw('rating_avg DESC NULLS LAST')
            ->orderByDesc('books.id')
            ->limit($limit)
            ->pluck('books.id')
            ->all();
    }

    /**
     * Buyable books of one series, never the excluded ones: books after $fromOrder first (reading order), then the
     * earlier ones (from book 1), then books without a number. With no $fromOrder, plain reading order.
     *
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    private function querySeriesBookIds(int $seriesId, ?int $fromOrder, array $excludeIds, int $limit): array
    {
        return $this->baseBuyableQuery()
            ->where('books.series_id', $seriesId)
            ->when(! empty($excludeIds), fn ($q) => $q->whereNotIn('books.id', $excludeIds))
            ->when($fromOrder !== null, fn ($q) => $q->orderByRaw(
                'CASE WHEN books.series_order > ? THEN 0 WHEN books.series_order IS NOT NULL THEN 1 ELSE 2 END',
                [$fromOrder],
            ))
            ->orderByRaw('books.series_order ASC NULLS LAST')
            ->orderBy('books.id')
            ->limit($limit)
            ->pluck('books.id')
            ->all();
    }

    /**
     * Series suggestions for a cart: for each series in the cart, the books after the furthest one in the cart
     * (then the earlier ones). Series take turns, so the next book of every series comes before the second of any.
     *
     * @param  list<int>  $cartBookIds
     * @param  list<int>  $excludeIds  already includes the cart books
     * @return list<int>
     */
    private function queryCartSeriesBookIds(array $cartBookIds, array $excludeIds, int $limit): array
    {
        $furthest = Book::query()
            ->whereIn('id', $cartBookIds)
            ->whereNotNull('series_id')
            ->groupBy('series_id')
            ->selectRaw('series_id, MAX(series_order) AS furthest, MIN(id) AS first_id')
            ->orderBy('first_id')
            ->get();

        $lists = $furthest
            ->map(fn ($row) => $this->querySeriesBookIds(
                (int) $row->series_id,
                $row->furthest === null ? null : (int) $row->furthest,
                $excludeIds,
                $limit,
            ))
            ->filter()
            ->values();

        $picked = [];
        for ($round = 0; count($picked) < $limit && $lists->contains(fn ($list) => isset($list[$round])); $round++) {
            foreach ($lists as $list) {
                if (isset($list[$round]) && count($picked) < $limit) {
                    $picked[] = $list[$round];
                }
            }
        }

        return $picked;
    }

    /**
     * Order statuses that are not a sale for rankings ("best sellers", "bought together"): not placed for real yet,
     * cancelled, or sent back. Deleted orders never count either. Processing and shipped (cash on delivery) do count.
     *
     * @return list<string>
     */
    private static function notSales(): array
    {
        return [OrderStatus::Pending->value, OrderStatus::Cancelled->value, OrderStatus::Returned->value];
    }

    /** Units sold per book in orders that count as sales (see notSales). */
    private function unitsSoldSubquery(): QueryBuilder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('book_variants', 'book_variants.id', '=', 'order_items.book_variant_id')
            ->whereNull('orders.deleted_at')
            ->whereNotIn('orders.status', self::notSales())
            ->groupBy('book_variants.book_id')
            ->selectRaw('book_variants.book_id, SUM(order_items.quantity) AS units_sold');
    }

    /**
     * Find co-purchased book IDs where books were ordered together in >= 2 valid orders.
     *
     * @return list<int>
     */
    private function queryCoPurchasedBookIds(int $targetBookId): array
    {
        return DB::table('order_items as oi2')
            ->join('book_variants as bv2', 'bv2.id', '=', 'oi2.book_variant_id')
            ->whereIn('oi2.order_id', function ($query) use ($targetBookId) {
                $query->select('oi.order_id')
                    ->from('order_items as oi')
                    ->join('book_variants as bv', 'bv.id', '=', 'oi.book_variant_id')
                    ->join('orders as o', 'o.id', '=', 'oi.order_id')
                    ->where('bv.book_id', $targetBookId)
                    ->whereNull('o.deleted_at')
                    ->whereNotIn('o.status', self::notSales());
            })
            ->where('bv2.book_id', '!=', $targetBookId)
            ->groupBy('bv2.book_id')
            ->havingRaw('COUNT(DISTINCT oi2.order_id) >= 2')
            ->orderByRaw('COUNT(DISTINCT oi2.order_id) DESC')
            ->limit(50)
            ->pluck('bv2.book_id')
            ->all();
    }

    /**
     * Filter a list of book IDs, preserving order, to only those that are currently visible and buyable.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function filterInStockAndVisibleIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $activeIds = $this->baseBuyableQuery()
            ->whereIn('books.id', $ids)
            ->pluck('books.id')
            ->all();

        $activeLookup = array_flip($activeIds);

        return array_values(array_filter($ids, fn ($id) => isset($activeLookup[$id])));
    }

    /**
     * Query best sellers in given categories.
     *
     * @param  list<int>  $categoryIds
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    private function queryCategoryBestSellers(array $categoryIds, array $excludeIds, int $limit): array
    {
        return $this->baseBuyableQuery()
            ->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $categoryIds))
            ->whereNotIn('books.id', $excludeIds)
            ->leftJoinSub($this->unitsSoldSubquery(), 'cat_sales', 'cat_sales.book_id', '=', 'books.id')
            ->withAvg('approvedReviews as rating_avg', 'rating')
            ->orderByRaw('cat_sales.units_sold DESC NULLS LAST')
            ->orderByRaw('rating_avg DESC NULLS LAST')
            ->orderByDesc('books.id')
            ->limit($limit)
            ->pluck('books.id')
            ->all();
    }

    /**
     * Query book IDs that are semantically similar by vector cosine distance.
     *
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    public function querySemanticSimilarBookIds(Book $targetBook, array $excludeIds = [], int $limit = 6): array
    {
        if (! config('shop.ai_similar_enabled')) {
            return [];
        }

        try {
            $targetEmbedding = BookEmbedding::where('book_id', $targetBook->id)->first();
            if (! $targetEmbedding || empty($targetEmbedding->embedding)) {
                return [];
            }

            $threshold = (float) config('shop.ai_similarity_threshold', 0.40);
            $targetVector = $targetEmbedding->embedding;

            static $hasVector = null;
            if ($hasVector === null) {
                try {
                    $hasVector = DB::table('pg_extension')->where('extname', 'vector')->exists();
                } catch (Throwable) {
                    $hasVector = false;
                }
            }

            if ($hasVector) {
                $vectorStr = '['.implode(',', $targetVector).']';

                $rawIds = DB::table('book_embeddings')
                    ->whereNotIn('book_id', array_merge([$targetBook->id], $excludeIds))
                    ->whereRaw('(embedding <=> ?) <= ?', [$vectorStr, $threshold])
                    ->orderByRaw('embedding <=> ? ASC', [$vectorStr])
                    ->limit($limit * 2)
                    ->pluck('book_id')
                    ->all();

                return array_slice($this->filterInStockAndVisibleIds($rawIds), 0, $limit);
            }

            return $this->querySimilarInMemory($targetVector, array_merge([$targetBook->id], $excludeIds), $limit, $threshold);
        } catch (Throwable $e) {
            Log::warning('Semantic similar books query failed', [
                'book_id' => $targetBook->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * In-memory cosine distance fallback for test/dev environments without pgvector.
     *
     * @param  list<float>  $targetVector
     * @param  list<int>  $excludeIds
     * @return list<int>
     */
    private function querySimilarInMemory(array $targetVector, array $excludeIds, int $limit, float $threshold): array
    {
        $candidates = BookEmbedding::query()
            ->whereNotIn('book_id', $excludeIds)
            ->get(['book_id', 'embedding']);

        $scored = [];
        foreach ($candidates as $candidate) {
            $candidateVector = $candidate->embedding;
            if (empty($candidateVector) || count($candidateVector) !== count($targetVector)) {
                continue;
            }

            // Cosine distance for unit vectors: 1.0 - dot_product
            $dot = 0.0;
            for ($i = 0, $len = count($targetVector); $i < $len; $i++) {
                $dot += $targetVector[$i] * $candidateVector[$i];
            }
            $distance = 1.0 - $dot;

            if ($distance <= $threshold) {
                $scored[] = ['id' => (int) $candidate->book_id, 'distance' => $distance];
            }
        }

        usort($scored, fn ($a, $b) => $a['distance'] <=> $b['distance']);
        $rawIds = array_column($scored, 'id');

        return array_slice($this->filterInStockAndVisibleIds($rawIds), 0, $limit);
    }

    /**
     * Base query for books that are visible and currently buyable (has in-stock physical or digital variant).
     */
    private function baseBuyableQuery(): Builder
    {
        return Book::query()
            ->visible()
            ->whereHas('activeVariants', fn ($v) => $v->where(fn ($w) => $w
                ->where('stock_quantity', '>', 0)
                ->orWhereIn('format', [BookFormat::Ebook->value, BookFormat::Audiobook->value])));
    }
}
