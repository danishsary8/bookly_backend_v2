<?php

namespace App\Services\Catalog;

use App\Http\Resources\BookResource;
use App\Models\Author;
use App\Models\Book;
use App\Models\Category;
use App\Models\Series;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * What the header search box shows while the shopper types: matching books, authors, categories and series, a
 * "did you mean" spelling when nothing matches, and trending searches when the box is empty.
 */
class SearchSuggestService
{
    public const BOOKS = 5;

    public const OTHERS = 4;

    public function __construct(private readonly SearchLog $log) {}

    /**
     * @return array{query: string, books: list<array>, authors: list<array{id:int,name:string,books_count:int}>,
     *     categories: list<array{id:int,name:string,slug:string}>, series: list<array{id:int,name:string}>,
     *     did_you_mean: ?string, trending: list<string>}
     */
    public function suggest(string $q): array
    {
        $q = SearchLog::normalize($q);
        $version = RecommendationService::catalogVersion();

        if ($q === '') {
            $ids = Cache::remember("search-suggest:v2:{$version}:empty", 600, fn () => [
                'trending' => $this->log->trending(),
                'categories' => $this->popularCategories(),
            ]);

            return $this->result($q, [], [], $ids['categories'], [], null, $ids['trending']);
        }

        if (Book::searchWords($q) === [] && Book::searchCode($q) === null) {
            return $this->result($q, [], [], [], [], null, []);
        }

        $found = Cache::remember("search-suggest:v2:{$version}:".hash('sha256', $q), 60, fn () => $this->find($q));

        return $this->result($q, $this->books($found['book_ids']), $found['authors'], $found['categories'], $found['series'], $found['did_you_mean'], []);
    }

    /** Plain arrays only (the cache cannot hold objects). */
    private function find(string $q): array
    {
        $bookIds = Book::query()->visible()->search($q)->orderByRelevance($q)->limit(self::BOOKS)->pluck('books.id')->all();
        $authors = $this->authors($q);
        $didYouMean = null;

        if ($bookIds === [] && $authors === [] && ($words = Book::typoSearchWords($q)) !== []) {
            $bookIds = Book::query()->visible()->typoSearch($words)->orderByTypoSimilarity($words)->limit(self::BOOKS)->pluck('books.id')->all();
            $didYouMean = $this->correct($q, $bookIds);
        }

        return [
            'book_ids' => $bookIds,
            'authors' => $authors,
            'categories' => $this->categories($q),
            'series' => $this->named(Series::query(), $q, fn (Series $s) => ['id' => $s->id, 'name' => $s->name]),
            'did_you_mean' => $didYouMean,
        ];
    }

    /** @param list<int> $ids */
    private function books(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $books = Book::query()->forCards()->whereIn('books.id', $ids)->get()->keyBy('id');
        $ordered = collect($ids)->map(fn ($id) => $books->get($id))->filter()->values();

        return BookResource::collection($ordered)->resolve(request());
    }

    private function authors(string $q): array
    {
        return Author::query()
            ->whereRaw("replace(authors.name, chr(8203), '') ILIKE ?", [self::like($q)])
            ->whereHas('books', fn (Builder $b) => $b->visible())
            ->withCount(['books as books_count' => fn (Builder $b) => $b->visible()])
            ->orderByDesc('books_count')
            ->orderBy('name')
            ->limit(self::OTHERS)
            ->get()
            ->map(fn (Author $a) => ['id' => $a->id, 'name' => $a->name, 'books_count' => (int) $a->books_count])
            ->all();
    }

    private function categories(string $q): array
    {
        $like = self::like($q);
        $prefix = self::escape($q).'%';

        return Category::query()
            ->where(fn (Builder $w) => $w
                ->whereRaw("replace(categories.name, chr(8203), '') ILIKE ?", [$like])
                ->orWhereRaw("replace(coalesce(categories.name_km, ''), chr(8203), '') ILIKE ?", [$like])
                ->orWhere('categories.name_zh', 'ILIKE', $like))
            ->orderByRaw('CASE WHEN categories.name ILIKE ? OR categories.name_km ILIKE ? OR categories.name_zh ILIKE ? THEN 0 ELSE 1 END', [$prefix, $prefix, $prefix])
            ->orderBy('name')
            ->limit(self::OTHERS)
            ->get()
            ->map(fn (Category $c) => self::categoryShape($c))
            ->all();
    }

    private function named(Builder $query, string $q, callable $shape): array
    {
        $table = $query->getModel()->getTable();

        return $query
            ->whereRaw("replace({$table}.name, chr(8203), '') ILIKE ?", [self::like($q)])
            ->orderByRaw("CASE WHEN {$table}.name ILIKE ? THEN 0 ELSE 1 END", [self::escape($q).'%'])
            ->orderBy('name')
            ->limit(self::OTHERS)
            ->get()
            ->map($shape)
            ->all();
    }

    private function popularCategories(): array
    {
        return Category::query()
            ->withCount(['books as books_count' => fn (Builder $b) => $b->visible()])
            ->orderByDesc('books_count')
            ->orderBy('name')
            ->limit(6)
            ->get()
            ->filter(fn (Category $c) => $c->books_count > 0)
            ->map(fn (Category $c) => self::categoryShape($c))
            ->values()
            ->all();
    }

    private static function categoryShape(Category $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            ...($c->name_km !== null ? ['name_km' => $c->name_km] : []),
            ...($c->name_zh !== null ? ['name_zh' => $c->name_zh] : []),
            'slug' => $c->slug,
        ];
    }

    /**
     * Rebuild what was typed with each misspelt word swapped for the nearest word from the books the typo search found.
     *
     * @param  list<int>  $bookIds
     */
    private function correct(string $q, array $bookIds): ?string
    {
        if ($bookIds === []) {
            return null;
        }
        $books = Book::query()->with(['authors:id,name', 'series:id,name'])->whereIn('id', $bookIds)->get();
        $vocabulary = [];
        foreach ($books as $book) {
            $texts = [$book->title, $book->series?->name ?? '', ...$book->authors->pluck('name')->all()];
            foreach ($texts as $text) {
                foreach (Book::searchWords((string) $text) as $word) {
                    if (mb_strlen($word) >= 3 && ! Book::isKhmerWord($word) && ! Book::isCjkWord($word)) {
                        $vocabulary[$word] = true;
                    }
                }
            }
        }

        $corrected = array_map(function (string $word) use ($vocabulary) {
            if (isset($vocabulary[$word]) || mb_strlen($word) < 3 || Book::isKhmerWord($word) || Book::isCjkWord($word)) {
                return $word;
            }
            $best = null;
            $bestDistance = max(1, intdiv(mb_strlen($word), 3)) + 1;
            foreach (array_keys($vocabulary) as $candidate) {
                $distance = levenshtein($word, $candidate);
                if ($distance < $bestDistance) {
                    [$best, $bestDistance] = [$candidate, $distance];
                }
            }

            return $best ?? $word;
        }, Book::searchWords($q));

        $suggestion = implode(' ', $corrected);

        return $suggestion !== '' && $suggestion !== implode(' ', Book::searchWords($q)) ? $suggestion : null;
    }

    private function result(string $q, array $books, array $authors, array $categories, array $series, ?string $didYouMean, array $trending): array
    {
        return [
            'query' => $q,
            'books' => $books,
            'authors' => $authors,
            'categories' => $categories,
            'series' => $series,
            'did_you_mean' => $didYouMean,
            'trending' => $trending,
        ];
    }

    private static function escape(string $q): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    }

    private static function like(string $q): string
    {
        return '%'.self::escape($q).'%';
    }
}
