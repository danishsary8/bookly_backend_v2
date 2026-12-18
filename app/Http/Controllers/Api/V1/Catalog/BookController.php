<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Enums\BookFormat;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookDetailResource;
use App\Http\Resources\BookResource;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Services\AI\SemanticSearchService;
use App\Services\Catalog\RecommendationService;
use App\Services\Catalog\SearchLog;
use App\Services\Offers\OfferService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BookController extends Controller
{
    public const SORTS = ['relevance', 'newest', 'price_asc', 'price_desc', 'title', 'rating', 'best_selling', 'most_reviewed', 'release_soon'];

    /** "Best selling" counts copies in orders placed in this many days (cancelled orders don't count). */
    public const BEST_SELLING_DAYS = 30;

    public function index(Request $request): AnonymousResourceCollection
    {
        if ($request->has('ids')) {
            $raw = $request->query('ids');
            $ids = is_array($raw) ? $raw : explode(',', (string) $raw);
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
            $ids = array_slice($ids, 0, 12);

            if (empty($ids)) {
                return BookResource::collection(new LengthAwarePaginator([], 0, 12, 1));
            }

            $books = $this->catalogQuery()
                ->whereIn('books.id', $ids)
                ->get();

            $ordered = collect($ids)
                ->map(fn ($id) => $books->firstWhere('id', $id))
                ->filter()
                ->values();

            $paginator = new LengthAwarePaginator($ordered, $ordered->count(), max(1, $ordered->count()), 1);

            return BookResource::collection($paginator);
        }

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'category_id' => ['nullable', 'integer'],
            'category_ids' => ['nullable', 'array', 'max:20'],
            'category_ids.*' => ['integer'],
            'formats' => ['nullable', 'array', 'max:5'],
            'formats.*' => [Rule::enum(BookFormat::class)],
            'age' => ['nullable', 'integer', 'min:0', 'max:18'],
            'school_grade' => ['nullable', 'integer', 'min:1', 'max:12'],
            'level' => ['nullable', 'string', Rule::in(Book::LEVELS)],
            'has_ebook' => ['nullable', 'boolean'],
            'coming_soon' => ['nullable', 'boolean'],
            'facets' => ['nullable', 'boolean'],
            'author_id' => ['nullable', 'integer'],
            'series_id' => ['nullable', 'integer'],
            'publisher_id' => ['nullable', 'integer'],
            'offer_id' => ['nullable', 'integer'],
            'format' => ['nullable', Rule::enum(BookFormat::class)],
            'language' => ['nullable', 'string', 'max:50'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0', Rule::when($request->filled('min_price'), 'gte:min_price')],
            'in_stock' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $term = trim($filters['q'] ?? '');
        $sort = $filters['sort'] ?? ($term !== '' ? 'relevance' : 'newest');

        $categoryIds = Category::withDescendants(array_values(array_unique(array_filter(array_map('intval', [
            ...(isset($filters['category_id']) ? [$filters['category_id']] : []), ...($filters['category_ids'] ?? []),
        ]), fn ($id) => $id > 0))));

        // Books an automatic offer covers (its page: "any 5 for $20"); an offer that is not live shows no books.
        $offer = isset($filters['offer_id'])
            ? collect(app(OfferService::class)->live())->first(fn ($o) => $o->id === (int) $filters['offer_id'] && ! $o->wholeSeries)
            : null;

        $filter = fn (Builder $q): Builder => $q
            ->when(isset($filters['offer_id']) && $offer === null, fn (Builder $q) => $q->whereRaw('1 = 0'))
            ->when($offer !== null && ! $offer->appliesToAll, fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereIn('books.id', $offer->bookIds ?: [0])
                ->orWhereIn('series_id', $offer->seriesIds ?: [0])
                ->orWhereHas('categories', fn ($c) => $c->whereIn('categories.id', $offer->categoryIds ?: [0]))))
            // A category covers its sub-categories ("Fiction" shows Fantasy books too); several categories = any of them.
            ->when($categoryIds !== [], fn (Builder $q) => $q->whereHas('categories', fn ($c) => $c->whereIn('categories.id', $categoryIds)))
            ->when($filters['formats'] ?? null, fn (Builder $q, $formats) => $q->whereHas('activeVariants', fn ($v) => $v->whereIn('format', $formats)))
            ->when(isset($filters['age']), fn (Builder $q) => $q->where('age_min', '<=', $filters['age'])->where(fn ($w) => $w->whereNull('age_max')->orWhere('age_max', '>=', $filters['age'])))
            ->when($filters['school_grade'] ?? null, fn (Builder $q, $grade) => $q->where('school_grade', $grade))
            ->when($filters['level'] ?? null, fn (Builder $q, $level) => $q->where('level', $level))
            ->when($request->boolean('has_ebook'), fn (Builder $q) => $q->whereHas('activeVariants', fn ($v) => $v->where('format', BookFormat::Ebook->value)))
            ->when($request->boolean('coming_soon'), fn (Builder $q) => $q->whereHas('activeVariants', fn ($v) => $v->where('release_date', '>', today())))
            ->when($filters['author_id'] ?? null, fn (Builder $q, $id) => $q->whereHas('authors', fn ($a) => $a->whereKey($id)))
            ->when($filters['series_id'] ?? null, fn (Builder $q, $id) => $q->where('series_id', $id))
            ->when($filters['publisher_id'] ?? null, fn (Builder $q, $id) => $q->where('publisher_id', $id))
            ->when($filters['language'] ?? null, fn (Builder $q, $lang) => $q->where('language', 'ilike', addcslashes($lang, '%_')))
            ->when($filters['format'] ?? null, fn (Builder $q, $format) => $q->whereHas('activeVariants', fn ($v) => $v->where('format', $format)))
            ->when(isset($filters['min_price']) || isset($filters['max_price']), fn (Builder $q) => $q->whereHas('activeVariants', fn ($v) => $v
                ->when($filters['format'] ?? null, fn ($v, $format) => $v->where('format', $format))
                ->when($request->boolean('has_ebook') && ! isset($filters['format']), fn ($v) => $v->where('format', 'ebook'))
                ->when(isset($filters['min_price']), fn ($v) => $v->where('price_usd', '>=', $filters['min_price']))
                ->when(isset($filters['max_price']), fn ($v) => $v->where('price_usd', '<=', $filters['max_price']))))
            ->when($request->boolean('in_stock'), fn (Builder $q) => $q->whereHas('activeVariants', fn ($v) => $v->where(fn ($w) => $w
                ->where('stock_quantity', '>', 0)
                ->orWhereIn('format', [BookFormat::Ebook->value, BookFormat::Audiobook->value]))));

        // The page comes from this request, not the global one, so a request built in code (the shop helper's "show more") pages too.
        $pageNumber = filter_var($request->input('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $page = function (Builder $query, callable $byRelevance) use ($sort, $filters, $pageNumber) {
            $priceSort = isset($filters['format']) || ($filters['has_ebook'] ?? false)
                ? BookVariant::query()->selectRaw('MIN(price_usd)')->whereColumn('book_id', 'books.id')->where('is_active', true)->where('format', $filters['format'] ?? 'ebook')
                : 'min_price';
            match ($sort) {
                'relevance' => $byRelevance($query),
                'price_asc' => $query->orderBy($priceSort),
                'price_desc' => $query->orderByDesc($priceSort),
                'title' => $query->orderBy('title'),
                // Customer reviews first; a book without any falls back to its Reader rating.
                'rating' => $query->orderByRaw('COALESCE((SELECT AVG(r.rating) FROM reviews r WHERE r.book_id = books.id AND r.is_approved = true), books.reader_rating) DESC NULLS LAST'),
                'most_reviewed' => $query->orderByDesc('review_count'),
                'best_selling' => $query->orderByDesc(self::copiesSold()),
                'release_soon' => $query->orderByRaw('(SELECT MIN(release_date) FROM book_variants WHERE book_id = books.id AND is_active = true AND release_date > CURRENT_DATE) ASC NULLS LAST'),
                default => $query->latest(),
            };

            return $query->orderByDesc('books.id')->paginate($filters['per_page'] ?? 20, ['*'], 'page', $pageNumber)->withQueryString();
        };

        $books = $page(
            $filter($this->catalogQuery()->when($term !== '', fn (Builder $q) => $q->search($term))),
            fn (Builder $q) => $term !== '' ? $q->orderByRelevance($term) : $q->latest(),
        );

        // Nothing found for a search: try again tolerating typos ("frankenstien", "sherlok"), same filters.
        $typo = false;
        if ($term !== '' && $books->total() === 0 && ($words = Book::typoSearchWords($term)) !== []) {
            $books = $page(
                $filter($this->catalogQuery()->typoSearch($words)),
                fn (Builder $q) => $q->orderByTypoSimilarity($words),
            );
            $typo = $books->total() > 0;
        }

        // When AI search is enabled, the query has 3+ words, and on page 1:
        // embed query, find up to 8 nearest books, and append after normal keyword results.
        if ($term !== '' && config('shop.ai_search_enabled') && (int) $request->input('page', 1) === 1) {
            $semanticService = app(SemanticSearchService::class);
            $existingIds = $books->getCollection()->pluck('id')->all();
            $meaningBooks = $semanticService->searchByMeaning($term, $existingIds, 8, $request->ip());

            if (! empty($meaningBooks)) {
                foreach ($meaningBooks as $mb) {
                    $mb->match = 'meaning';
                }
                $combined = $books->getCollection()->concat($meaningBooks);
                $newTotal = $books->total() + count($meaningBooks);
                $books = new LengthAwarePaginator(
                    $combined,
                    $newTotal,
                    $books->perPage(),
                    $books->currentPage(),
                    ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => $request->query()]
                );
            }
        }

        // Count real searches (page 1 of a routed request) for trending and staff insights; the helper bot's internal
        // calls have no route and the header box uses /search/suggest, so half-typed words are not counted.
        if ($term !== '' && $request->route() !== null && (int) $request->input('page', 1) === 1) {
            app(SearchLog::class)->record($term, $books->total(), $request->ip());
        }

        $collection = BookResource::collection($books);
        if ($request->boolean('facets')) {
            $collection->additional(['facets' => $this->facets($filter($this->catalogQuery()->when($term !== '', fn (Builder $q) => $q->search($term))))]);
        }

        return $term !== '' ? $collection->additional(['search' => ['typo_tolerant' => $typo]]) : $collection;
    }

    public function show(int $book): BookDetailResource
    {
        $model = $this->catalogQuery()
            ->with(['categories', 'publisher', 'series'])
            ->findOrFail($book);

        return new BookDetailResource($model);
    }

    public function nextVolume(int $book): JsonResponse
    {
        $targetBook = Book::query()->visible()->findOrFail($book);
        if (! $targetBook->series_id) {
            return response()->json(['data' => null]);
        }

        $next = $this->catalogQuery()
            ->where('books.series_id', $targetBook->series_id)
            ->where(function (Builder $q) use ($targetBook) {
                if ($targetBook->series_order !== null) {
                    $q->where('books.series_order', '>', $targetBook->series_order);
                } else {
                    $q->where('books.id', '>', $targetBook->id);
                }
            })
            ->orderByRaw('books.series_order ASC NULLS LAST')
            ->orderBy('books.id')
            ->first();

        return response()->json([
            'data' => $next ? new BookResource($next) : null,
        ]);
    }

    public function alsoBought(Request $request, int $book, RecommendationService $recommender): AnonymousResourceCollection
    {
        return $this->related($request, $book, $recommender);
    }

    public function related(Request $request, int $book, RecommendationService $recommender): AnonymousResourceCollection
    {
        $targetBook = Book::query()->visible()->findOrFail($book);
        $limit = max(1, min(12, (int) $request->query('limit', 6)));

        // Each related book says why it is there (series, similar, also_bought, same_author, same_category, popular).
        $results = $recommender->getRecommendationsForBook($targetBook, $limit);
        $books = $this->catalogQuery()->whereIn('books.id', array_column($results, 'id'))->get()->keyBy('id');

        $ordered = collect($results)->map(function (array $item) use ($books) {
            $b = $books->get($item['id']);
            if ($b) {
                $b->recommendation_reason = $item['reason'];
            }

            return $b;
        })->filter()->values();

        return BookResource::collection($ordered);
    }

    public function recommendations(Request $request, RecommendationService $recommender): AnonymousResourceCollection
    {
        $limit = max(1, min(12, (int) $request->query('limit', 6)));

        $cartRaw = $request->query('cart_ids');
        $cartIds = is_array($cartRaw) ? $cartRaw : explode(',', (string) $cartRaw);
        $cartIds = array_values(array_unique(array_filter(array_map('intval', $cartIds), fn ($id) => $id > 0)));

        $excludeRaw = $request->query('exclude_ids');
        $excludeIds = is_array($excludeRaw) ? $excludeRaw : explode(',', (string) $excludeRaw);
        $excludeIds = array_values(array_unique(array_filter(array_map('intval', $excludeIds), fn ($id) => $id > 0)));

        $results = $recommender->getRecommendedIdsForCart($cartIds, $excludeIds, $limit);
        $books = $this->catalogQuery()->whereIn('books.id', $results)->get();

        return BookResource::collection(collect($results)->map(fn ($id) => $books->firstWhere('id', $id))->filter()->values());
    }

    /** Visible books with everything the book cards need, loaded in a fixed number of queries. */
    /** Copies of the book sold in the last BEST_SELLING_DAYS days (a sub-query for ordering). */
    private static function copiesSold(): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('book_variants', 'book_variants.id', '=', 'order_items.book_variant_id')
            ->whereColumn('book_variants.book_id', 'books.id')
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value])
            ->whereNull('orders.deleted_at')
            ->where('orders.placed_at', '>=', now()->subDays(self::BEST_SELLING_DAYS))
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0)');
    }

    /**
     * How many books each choice would show with the other filters kept (so the filter panel can hide empty choices):
     * formats, languages, top-level categories, school grades and English levels, plus how many have a reader age.
     *
     * @return array<string, array<string, int>>
     */
    private function facets(Builder $filtered): array
    {
        $ids = (clone $filtered)->setEagerLoads([])->reorder()->select('books.id');
        $books = DB::table('books')->joinSub($ids, 'f', 'f.id', '=', 'books.id');

        $count = fn ($rows) => $rows->mapWithKeys(fn ($r) => [(string) $r->k => (int) $r->n])->all();

        return [
            'formats' => $count(DB::table('book_variants')->joinSub($ids, 'f', 'f.id', '=', 'book_variants.book_id')
                ->where('book_variants.is_active', true)->groupBy('format')->selectRaw('format AS k, COUNT(DISTINCT book_variants.book_id) AS n')->get()),
            'languages' => $count((clone $books)->groupBy('language')->selectRaw('language AS k, COUNT(*) AS n')->get()),
            'categories' => $count(DB::table('book_categories')->joinSub($ids, 'f', 'f.id', '=', 'book_categories.book_id')
                ->join('categories', 'categories.id', '=', 'book_categories.category_id')
                ->whereNull('categories.deleted_at')
                ->groupByRaw('COALESCE(categories.parent_id, categories.id)')
                ->selectRaw('COALESCE(categories.parent_id, categories.id) AS k, COUNT(DISTINCT book_categories.book_id) AS n')->get()),
            'school_grades' => $count((clone $books)->whereNotNull('school_grade')->groupBy('school_grade')->selectRaw('school_grade AS k, COUNT(*) AS n')->get()),
            'levels' => $count((clone $books)->whereNotNull('level')->groupBy('level')->selectRaw('level AS k, COUNT(*) AS n')->get()),
            // Books with a reader age set (the age filter is only worth showing when there are some).
            'with_age' => (clone $books)->whereNotNull('age_min')->count(),
        ];
    }

    private function catalogQuery(): Builder
    {
        return Book::query()->forCards();
    }
}
