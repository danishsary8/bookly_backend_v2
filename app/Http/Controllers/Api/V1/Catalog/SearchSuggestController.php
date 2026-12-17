<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Services\Catalog\SearchSuggestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /search/suggest?q= : what the header search box lists while the shopper types (not counted as a search). */
class SearchSuggestController extends Controller
{
    public function __invoke(Request $request, SearchSuggestService $suggestions): JsonResponse
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:200']]);

        return response()->json(['data' => $suggestions->suggest((string) ($input['q'] ?? ''))]);
    }
}
