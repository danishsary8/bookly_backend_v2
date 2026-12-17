<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Models\SearchQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /staff/search-insights?days=30 : what shoppers searched most, and searches that found no books (books worth stocking
 * or spellings worth adding to a title or description). Text only; no shopper data is kept.
 */
class SearchInsightsController extends Controller
{
    private const ROWS = 20;

    public function __invoke(Request $request): JsonResponse
    {
        $days = max(1, min(90, (int) $request->query('days', 30)));
        $recent = fn () => SearchQuery::query()->where('last_searched_at', '>=', now()->subDays($days));
        $shape = fn (SearchQuery $row) => [
            'term' => $row->term,
            'searches' => $row->searches,
            'last_results' => $row->last_results,
            'last_searched_at' => $row->last_searched_at?->toIso8601String(),
        ];

        return response()->json(['data' => [
            'days' => $days,
            'top' => $recent()->where('last_results', '>', 0)->orderByDesc('searches')->orderByDesc('last_searched_at')->limit(self::ROWS)->get()->map($shape)->all(),
            'no_results' => $recent()->where('last_results', 0)->orderByDesc('searches')->orderByDesc('last_searched_at')->limit(self::ROWS)->get()->map($shape)->all(),
        ]]);
    }
}
