<?php

namespace App\Services\Catalog;

use App\Models\SearchQuery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Counts what shoppers search for. Only the normalized text is stored; the IP is used (hashed, in the cache) just so one
 * browser counts once per term per day, which keeps one person from pushing a term into "trending".
 */
class SearchLog
{
    public const TRENDING_MIN_SEARCHES = 3;

    public const TRENDING_DAYS = 30;

    /** Insights show at most 90 days and trending 30, so older terms are never shown again. */
    public const KEEP_DAYS = 180;

    public static function normalize(string $term): string
    {
        $term = mb_strtolower($term, 'UTF-8');
        $term = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $term);
        $term = trim(preg_replace('/\s+/u', ' ', $term));

        return mb_substr($term, 0, 100);
    }

    public function record(string $term, int $results, ?string $ip): void
    {
        $term = self::normalize($term);
        if (mb_strlen($term) < 2 || self::looksPersonal($term)) {
            return;
        }

        $seenKey = 'search-log:'.hash('sha256', ($ip ?? '').'|'.$term.'|'.now()->toDateString());
        if (! Cache::add($seenKey, 1, now()->endOfDay())) {
            return;
        }

        $now = now();
        DB::statement(
            'INSERT INTO search_queries (term, searches, last_results, last_searched_at, created_at, updated_at) VALUES (?, 1, ?, ?, ?, ?)
             ON CONFLICT (term) DO UPDATE SET searches = search_queries.searches + 1, last_results = EXCLUDED.last_results,
             last_searched_at = EXCLUDED.last_searched_at, updated_at = EXCLUDED.updated_at',
            [$term, max(0, $results), $now, $now, $now],
        );
    }

    /** @return list<string> */
    public function trending(int $limit = 6): array
    {
        return SearchQuery::query()
            ->where('last_searched_at', '>=', now()->subDays(self::TRENDING_DAYS))
            ->where('searches', '>=', self::TRENDING_MIN_SEARCHES)
            ->where('last_results', '>', 0)
            ->orderByDesc('searches')
            ->orderByDesc('last_searched_at')
            ->limit($limit)
            ->pluck('term')
            ->all();
    }

    /** Deletes terms nobody searched for in KEEP_DAYS days. Returns how many were removed. */
    public function prune(): int
    {
        return SearchQuery::where('last_searched_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }

    /** An email address or a phone-like run of digits: never stored. */
    private static function looksPersonal(string $term): bool
    {
        return str_contains($term, '@') || preg_match('/\d[\d\s().+-]{5,}\d/u', $term) === 1;
    }
}
