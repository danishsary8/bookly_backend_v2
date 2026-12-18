# Smarter search, suggestions, similar books and helper bot — design

Date: 2026-12-17. Repos: `bookly_backend_v2` (API) and `bookly_frontend` (storefront). Approved by the owner in chat ("Smarter rules first").

## Why
Shoppers find books mainly through the header search box and the helper bot. Today the search box only lists up to 6 books plus
the shopper's recent searches. "Did you mean…?" is guessed in the browser. The bot forgets the previous message. Similar
books carry no reason except "similar" (and only when AI is on). The owner wants all four to feel smarter. It must work today with AI
switched off (no Gemini key on production) and leave room to plug in an AI model later.

## Goals
1. **Suggestions endpoint** `GET /api/v1/search/suggest?q=`: books, authors, categories and series matching what is typed.
   It also gives a server-side "did you mean" correction (pg_trgm) when nothing matches. With an empty `q` it lists trending
   searches and popular categories.
2. **Search log**: count what shoppers search (normalized text, no user or IP stored). It feeds "trending searches" and gives
   staff a list of searches that found nothing.
3. **Search box redesign**: grouped suggestions (Searches / Books / Authors / Categories & series), trending searches when the box is empty,
   the server's "did you mean", and the same keyboard/ARIA behaviour as today.
4. **Similar books with reasons**: each related book carries `recommendation_reason` (`series`, `similar`, `also_bought`,
   `same_author`, `same_category`, `popular`). The book page shows a short label. Without AI, add a content step: books sharing
   the most categories with the same language.
5. **Helper bot**:
   - conversation context: the API returns `context` (the book filters it used) and the client sends it back, so "cheaper ones",
     "in Khmer" or "ebooks only" refine the last book search;
   - new intents: "books by <author>" and "books like <title>" (uses the similar-books logic);
   - when a book search finds nothing, try typo-tolerant search, then drop the text and keep the filters, and say so;
   - follow-up suggestion chips (`suggestions`) on every answer;
   - all text in en + km.

## Non-goals / anti-goals
- No paid AI calls, no new external service. Semantic search stays as it is (off unless configured).
- Do not store shopper identity, IPs or emails in the search log. Do not show a trending term unless several separate searches
  made it and it found books (so one person cannot push text onto the home search box).
- Do not break existing endpoints. `/books`, `/books/{id}/related` and `/assistant` stay backward compatible (new fields only).
- No changes to existing migrations; one new migration for the search log.

## Approaches considered (bot)
- **A. Smarter rules (picked).** Free, fast, testable, works on production now. It only understands what it is taught.
- B. Gemini generative answers with rules as fallback. Understands anything, but costs per message and needs a key. Left
  possible later: `AssistantEngine` stays the interface, so a Gemini engine could wrap `RulesEngine`.

## Approaches considered (suggestions)
- **One new suggest endpoint (picked).** One round trip per keystroke pause, grouped results, server-side correction.
- Several calls from the browser (`/books`, `/authors`, `/categories`). More requests, no correction, no trending.

## Decided calls (builder's, owner can correct)
- Trending = search-log terms with ≥ 3 counted searches in the last 30 days that found books, plus a de-dupe so the same
  browser/IP counts once per term per day (cache key on a hash, nothing stored in the table).
- Suggest is throttled with the existing `catalog` limiter and cached for 60 s per normalized query.
- Staff get `GET /staff/search-insights` (top searches, searches with no results), shown on a small admin page.
