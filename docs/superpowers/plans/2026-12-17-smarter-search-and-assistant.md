# Smarter Search, Suggestions, Similar Books and Helper Bot — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Grouped search suggestions with trending searches and a server-side "did you mean", similar books that say why, and a helper bot that keeps context and understands more questions. All of it rule-based, with no AI key needed.

**Architecture:** The backend gets a `SearchSuggestService` behind `GET /search/suggest`, a `search_queries` log written by `/books` searches, reason-tagged recommendations, and an extended `RulesEngine` with a client-held `context`. The frontend's `LiveSearch` moves to the suggest endpoint and `AssistantPanel` sends `context` back and shows chips.

**Tech Stack:** Laravel 13 / PostgreSQL 16 (pg_trgm), PHPUnit. React 19 + TanStack Query + Vitest + Playwright (frontend).

**Spec:** `docs/superpowers/specs/2026-12-17-smarter-search-and-assistant-design.md`

## Global Constraints
- Backward compatible: `/books`, `/books/{id}/related`, `/assistant` only gain fields.
- No shopper identity, IP or email stored in `search_queries`.
- Trending: ≥ 3 counted searches in the last 30 days, last search found ≥ 1 book; one count per term per IP hash per day.
- en + km text for every new message (`lang/en`, `lang/km`).
- Do not edit existing migrations; add one new one.
- Commits: human-style messages, no tool names; branch `claude/blissful-ramanujan-kg733a` in both repos.
- Log finished steps in `docs/WORKLOG.md` of each repo.

## Review Focus
- Khmer input (no spaces, zero-width spaces) in suggest: must not crash and should match like `/books` does → test in Task 1.
- `q` of only punctuation / `%` / `_`: empty groups, never a SQL wildcard match-all → test in Task 1.
- A forged or oversized `context` sent to `/assistant` (unknown keys, arrays, huge numbers): ignored or clamped, never 500 → test in Task 4.
- Typing fast in the search box: stale responses must not overwrite newer ones (key the query on the term) → Task 6 test.
- Book deleted or hidden after being logged: a trending term still only lists visible books, and suggest never returns hidden books → test in Task 1.

---

### Task 1: Search log + suggest endpoint (backend)

**Files:**
- Create: `database/migrations/2026_12_17_000001_create_search_queries_table.php` (`id`, `term` string(100) unique, `searches` uint default 0, `last_results` uint default 0, `last_searched_at` timestamp, index on `last_searched_at`)
- Create: `app/Models/SearchQuery.php`, `app/Services/Catalog/SearchLog.php`, `app/Services/Catalog/SearchSuggestService.php`, `app/Http/Controllers/Api/V1/Catalog/SearchSuggestController.php`
- Modify: `BookController::index` (record page-1 searches), `routes/api.php`, `AppServiceProvider` (limiter `suggest`: 120/min per IP)
- Test: `tests/Feature/Catalog/SearchSuggestTest.php`, `tests/Feature/Catalog/SearchLogTest.php`

**Interfaces:**
- Produces: `SearchLog::normalize(string): string` (lower-case, collapse spaces, strip zero-width chars, max 100), `SearchLog::record(string $term, int $results, ?string $ip): void`, `SearchLog::trending(int $limit = 6): list<string>`
- Produces: `SearchSuggestService::suggest(string $q): array{query:string, books:list<array>, authors:list<{id,name,books_count}>, categories:list<{id,name,slug}>, series:list<{id,name}>, did_you_mean:?string, trending:list<string>}`
- Produces: `GET /api/v1/search/suggest?q=` → `{data: <that array>}`. Books use the same card fields as `BookResource` (up to 5), and authors, categories and series are up to 4 each.

- [ ] Tests (write first, see them fail):
  - `test_suggest_groups_books_authors_categories_and_series` (q "tolk" → author Tolkien, books by him, category not matched)
  - `test_suggest_offers_did_you_mean_when_nothing_matches` (q "frankenstien" → did_you_mean "frankenstein")
  - `test_empty_query_lists_trending_and_categories` (3 logged searches of "harry potter" from different IPs → trending contains it, books empty)
  - `test_trending_needs_three_searches_with_results` (2 searches → absent; 3 searches whose last had 0 results → absent)
  - `test_same_ip_counts_once_per_day`
  - `test_wildcards_and_punctuation_match_nothing` (q "%%" and "__" → all groups empty, 200)
  - `test_khmer_query_matches_title` (title with U+200B inside; q without it → book found)
  - `test_hidden_books_never_suggested`
  - `test_book_search_page_one_is_logged_page_two_is_not` (`GET /books?q=...`)
- [ ] Implement. Author match: `name ILIKE %q%` escaped, ordered by visible book count. "Did you mean": only when books + authors are empty and the query has no digits. The best `word_similarity` ≥ 0.4 among book titles, author names and series names becomes the corrected term (lower-cased). Cache suggest 60 s per normalized q (not the trending part when q is empty: cache 10 min).
- [ ] `php artisan test --filter='SearchSuggest|SearchLog'` passes; commit "Add search suggestions endpoint and search log".

### Task 2: Staff search insights (backend + docs)

**Files:** Create `app/Http/Controllers/Api/V1/Staff/SearchInsightsController.php`. Modify `routes/api.php` (staff group, ability `reports:view,admin`) and `docs/API.md`. Test `tests/Feature/Staff/SearchInsightsTest.php`.
- Produces: `GET /staff/search-insights?days=30` → `{data:{top:[{term,searches,last_results,last_searched_at}], no_results:[…same]}}`, 20 each, `days` clamped 1–90.
- [ ] Tests: staff with the ability sees both lists; a customer token gets 403; `days=999` is clamped.
- [ ] Implement; pass; commit "Add staff search insights".

### Task 3: Similar books with reasons (backend)

**Files:** Modify `RecommendationService` (compute `list<array{id:int, reason:string}>`, cache key bump `:v2`) and `BookController::related`. Test `tests/Feature/Catalog/RelatedReasonsTest.php`.
- Produces: `RecommendationService::getRecommendationsForBook(Book, int $limit): list<array{id:int, reason:string}>`. `getRecommendedIdsForBook` stays and maps to ids. Reasons: `series`, `similar`, `also_bought`, `same_author` (category+author step and author step), `same_category`, `popular`.
- New content step between co-purchase and category+author: books sharing ≥ 2 categories with the target, same language, ordered by shared count desc then units sold → reason `same_category`.
- [ ] Tests: series book → `series`; co-bought twice → `also_bought`; same author → `same_author`; shares two categories → `same_category` and ranked above one sharing one; fallback → `popular`; old field `recommendation_reason: similar` still set when AI similar matches (existing tests pass).
- [ ] Implement; full `tests/Feature/Catalog` passes; commit "Tag related books with why they are recommended".

### Task 4: Helper bot context, new intents, fallbacks, chips (backend)

**Files:** Modify `AssistantController` (accept `context`), `RulesEngine`, `BookQueryParser` (add `parseRefinement`), `lang/{en,km}/assistant.php`, `docs/API.md`. Test `tests/Feature/Assistant/AssistantContextTest.php`.
- Interfaces: request `{question, context?: {filters?: {q?, category_id?, max_price?, language?, format?, has_ebook?, sort?, level?, school_grade?}}}`. Response adds `context: {filters}|null`, `suggestions: list<string>` (≤ 4, in the request language), `notice: ?string`.
- `BookQueryParser::parseRefinement(string $question, array $previous): ?array` returns merged filters when the question is a refinement (cheaper/under $N, in khmer/english, ebook(s), paperback, newest, popular/best selling, "more"); "cheaper" without a number = previous `max_price` × 0.7 rounded to cents, or `max_price` = 10.00 when there was none. Returns null otherwise.
- New intents in `RulesEngine`: `author` ("books by X", "X's books", "ស្នាដៃ X") → `/books?author_id=`; `similar` ("books like X", "similar to X", "ដូច X") → find best title match, answer with related books (Task 3) and link `/books/{id}`.
- Book search fallback order: exact → typo (`typoSearch`) with `notice` "showing similar spellings" → drop `q`, keep filters, `notice` "nothing matched, here are related picks"; empty filters → best sellers.
- Context sanitizing: unknown keys dropped, scalars only, `max_price` 0–100000, ints clamped, `q` ≤ 200 chars.
- [ ] Tests: "manga" then "cheaper ones" with returned context → filters keep the category, max_price set; "in khmer" adds language; "books by <author>" lists only their books; "books like <title>" returns related, not the book itself; misspelled title → typo notice + books; a forged context (`{"filters":{"evil":1,"max_price":"1e99","category_id":[1]}}`) → 200, sanitized; suggestions present on greeting, books and unknown; existing `RulesEngineTest`/`AssistantApiTest` still pass.
- [ ] Implement; pass; commit "Give the helper bot conversation context and more ways to find books".

### Task 5: Frontend API layer + types

**Files:** Modify `src/api/endpoints/catalog.ts` (`catalogQueries.suggest(q)`, key `["catalog","suggest",q]`, staleTime 60 s), `src/api/endpoints/assistant.ts` (`ask(question, context?)`), `src/api/types.ts` (`SearchSuggestions`, `AssistantContext`, reason union), `src/api/endpoints/staff*.ts` (`searchInsights(days)`). Tests ride with Tasks 6–8.

### Task 6: LiveSearch grouped suggestions

**Files:** Modify `src/components/shell/LiveSearch.tsx`, `src/i18n` dictionaries (en, km). Test `src/components/shell/shell.test.tsx` (extend).
- Behaviour: an empty focused box shows Recent searches (existing) and then Trending. Typing ≥ 2 chars shows the groups Books, then Authors (→ `/authors/{id}`), then Categories (→ `/categories/{slug}`), then Series (→ `/series/{id}`), then "Did you mean X?" (→ `/search?q=X`) and then "See all results". There is one flat option list for ↑/↓ with `aria-activedescendant`, and group headings are `role="presentation"`.
- [ ] Tests: groups render with headings; ↓ walks across groups in order; Enter on an author navigates to the author page; did-you-mean shows when the API returns one; trending shows on focus with an empty box; a slow old response doesn't replace a newer term's results.
- [ ] Implement per `design-system/bookly/MASTER.md` §6.20; lint/typecheck/test pass; commit "Group header search suggestions and show trending searches".

### Task 7: Related-book reason labels + search page did-you-mean

**Files:** Modify `BookCard.tsx` (badge per reason; keep `similar`), the i18n dictionaries, and `SearchNotices.tsx` (prefer `did_you_mean` from a suggest query when `typoTolerant`). Tests in `book-card.test.tsx` and the catalog tests.
- [ ] Tests: each reason shows its en/km label; unknown reason shows nothing.
- [ ] Implement; pass; commit "Show why each related book is recommended".

### Task 8: AssistantPanel context + chips + notice

**Files:** Modify `src/features/assistant/AssistantPanel.tsx`, the i18n dictionaries, and `assistant.test.tsx`.
- Behaviour: keep the last answer's `context` in panel state and send it with the next question. Render `suggestions` as buttons that send that text, and `notice` as a muted line above the book cards. Reset the context when the panel is cleared.
- [ ] Tests: second question carries context from the first answer; clicking a chip sends it; notice renders.
- [ ] Implement; pass; commit "Let the helper keep context and offer follow-up questions".

### Task 9: Admin search insights page

**Files:** Create `src/pages/admin/SearchInsightsPage.tsx`; add a route + nav entry in `adminNav.ts` (under Reports, ability `reports:view`). Test `src/pages/admin/search-insights.test.tsx`.
- [ ] Tests: renders both tables; days select refetches.
- [ ] Implement; pass; commit "Add search insights page for staff".

### Task 10: Verification and worklogs
- [ ] Backend: `vendor/bin/pint --test`, full `php artisan test`.
- [ ] Frontend: `npm run lint`, `npm run typecheck`, `npm test`, `npm run build`.
- [ ] Runtime: local API on :8000 with seeded data + Vite on :5173 pointed at it. In Playwright, type in the header search (groups, keyboard, did-you-mean, trending), open a book page (reason labels), and in the helper ask "manga", then "cheaper ones", then a chip. Check the admin search insights page too. Take screenshots.
- [ ] Update both `docs/WORKLOG.md` files and push both branches.
