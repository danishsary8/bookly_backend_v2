<?php

namespace App\Services\Assistant;

use App\Http\Controllers\Api\V1\Catalog\BookController;
use App\Http\Resources\BookResource;
use App\Models\AssistantFaq;
use App\Models\Author;
use App\Models\Book;
use App\Models\Customer;
use App\Models\Order;
use App\Services\Catalog\RecommendationService;
use App\Services\Orders\DeliveryArea;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RulesEngine implements AssistantEngine
{
    /** Common English words that alone never make a title search ("what can you do"). */
    private const CHAT_WORDS = ['a', 'an', 'the', 'i', 'me', 'my', 'you', 'your', 'we', 'it', 'is', 'are', 'am', 'be', 'was', 'do', 'does', 'did', 'can', 'could', 'will', 'would', 'should', 'what', 'who', 'why', 'how', 'when', 'where', 'which', 'there', 'here', 'this', 'that', 'to', 'of', 'in', 'on', 'for', 'and', 'or', 'not', 'no', 'yes', 'ok', 'okay', 'please', 'help', 'need', 'want', 'have', 'has', 'any', 'some', 'so', 'just', 'really', 'up', 'good', 'great', 'nice', 'cool', 'bye'];

    public function __construct(private readonly QuestionText $text, private readonly BookQueryParser $parser) {}

    /** Chips offered after answers that are not a book list (each one is a question this engine understands). */
    /** "it", "this one", "that book": the book from the last answer (context book_id). */
    private const POINTER = '/^(?:it|this|that|them|these|those|this book|that book|this one|that one|the book|the one)$/u';

    /** Asking for a person: a verb and someone to talk to, so "a book for someone" is not a handoff. */
    private const HANDOFF = '/\b(?:talk|speak|chat|connect me)\s+(?:to|with)\s+(?:a\s+|an\s+|your\s+)?(?:human|person|someone|somebody|staff|agent|representative|real person|team)\b|\breal (?:person|human)\b|\bcustomer (?:service|support|care)\b|\blive (?:agent|chat)\b|និយាយជាមួយ(?:មនុស្ស|បុគ្គលិក)/u';

    private const STARTER_CHIPS = ['best_sellers', 'new_arrivals', 'delivery', 'track_order'];

    public function answer(string $question, ?Customer $customer, array $context = []): array
    {
        $normalized = $this->text->normalize($question);
        if (($refined = $this->parser->parseRefinement($question, (array) ($context['filters'] ?? []))) !== null) {
            return $this->books($refined);
        }
        $lastBookId = BookQueryParser::bookId($context['book_id'] ?? null);
        if ($this->matches($normalized, ['cancel', 'បោះបង់']) && $this->matches($normalized, ['order', 'orders', 'ការបញ្ជាទិញ'])) {
            return $this->result('cancel_order', __('assistant.cancel_order'), '/account/orders');
        }
        if (preg_match(self::HANDOFF, $normalized)) {
            return $this->result('handoff', __('assistant.handoff'), handoff: true);
        }
        if (! $this->matches($normalized, ['cancel', 'return', 'rate', 'បោះបង់', 'ត្រឡប់', 'វាយតម្លៃ'])
            && ($this->matches($normalized, ['order status', 'my order', 'where is my order', 'track order', 'ការបញ្ជាទិញ', 'តាមដាន'])
                || ($this->matches($normalized, ['order']) && $this->matches($normalized, ['status', 'where', 'track'])))) {
            return $this->order($question, $customer);
        }
        if (($answer = $this->byAuthor($normalized, $lastBookId)) !== null || ($answer = $this->similarTo($normalized, $lastBookId)) !== null || ($answer = $this->bookFact($normalized, $lastBookId)) !== null) {
            return $answer;
        }
        foreach (AssistantFaq::where('is_active', true)->cursor() as $faq) {
            foreach ([$faq->question_en, $faq->question_km, ...($faq->keywords ?? [])] as $keyword) {
                $needle = $this->text->normalize((string) $keyword);
                if ($needle !== '' && $this->matches($normalized, [$needle])) {
                    $faq->increment('hits');

                    return $this->result('faq', app()->getLocale() === 'km' ? $faq->answer_km : $faq->answer_en);
                }
            }
        }
        if (($this->matches($normalized, ['search', 'find', 'manga', 'comics', 'grade', 'english file', 'under', 'below', 'best seller', 'best sellers', 'bestseller', 'bestsellers', 'popular', 'new arrival', 'new arrivals', 'recommend', 'ebooks', 'e books', 'audiobooks', 'cheap', 'cheapest', 'top rated', 'highest rated', 'best rated', 'year old', 'years old', 'gift', 'gifts', 'present', 'something to read', 'what should i read', 'what to read', 'អាយុ', 'កាដូ', 'អំណោយ', 'ស្វែងរក', 'ថ្នាក់ទី', 'ក្រោម', 'លក់ដាច់', 'ពេញនិយម', 'ណែនាំ'])
                || preg_match('/\b[abc][12]\b/u', $normalized))
            && ! $this->matches($normalized, ['read ebook', 'read ebooks', 'ebook help', 'download', 'device', 'my phone', 'on my phone', 'how do i read', 'how to read', 'អានសៀវភៅ', 'ឧបករណ៍'])) {
            return $this->booksFor($this->text->redact($question));
        }
        if ($this->matches($normalized, ['deliver', 'delivery', 'shipping', 'ដឹកជញ្ជូន'])) {
            $answer = __('assistant.delivery', ['phnom' => DeliveryArea::fee(DeliveryArea::PHNOM_PENH), 'provinces' => DeliveryArea::fee(DeliveryArea::PROVINCES)]);
            if (DeliveryArea::freeShippingThreshold() !== null) {
                $answer .= __('assistant.free_delivery', ['threshold' => DeliveryArea::freeShippingThreshold()]);
            }
            $provinces = collect(DeliveryArea::PROVINCES_LIST)->where('area', DeliveryArea::PROVINCES);
            $answer .= __('assistant.delivery_time', ['phnom_days' => DeliveryArea::PROVINCES_LIST[0]['days_min'], 'province_min' => $provinces->min('days_min'), 'province_max' => $provinces->max('days_max')]);

            return $this->result('delivery', $answer, '/shipping');
        }
        foreach ([
            'offers' => [['offer', 'offers', 'discount', 'discounts', 'promotion', 'promotions', 'deal', 'deals', 'bundle', 'ប្រូម៉ូសិន', 'បញ្ចុះតម្លៃ'], '/offers'],
            'coupons' => [['coupon', 'coupons', 'promo code', 'voucher', 'reward', 'គូប៉ុង', 'ប័ណ្ណបញ្ចុះតម្លៃ'], '/cart'],
            'preorder' => [['preorder', 'pre order', 'backorder', 'back order', 'កុម្ម៉ង់ទុកមុន', 'បញ្ជាទិញមុន', 'រង់ចាំស្តុក'], '/books'],
            'wishlist' => [['wishlist', 'reading list', 'reading lists', 'price drop', 'បញ្ជីប្រាថ្នា', 'បញ្ជីចង់បាន', 'បញ្ជីអាន'], '/account/wishlist'],
            'credit' => [['store credit', 'wallet', 'referral', 'refer a friend', 'ឥណទានហាង', 'ណែនាំមិត្តភក្តិ'], '/account'],
            'payment' => [['payment', 'pay', 'khqr', 'bakong', 'cash on delivery', 'ទូទាត់', 'បង់ប្រាក់'], '/checkout'],
            'returns' => [['return', 'refund', 'ត្រឡប់', 'បង្វិលប្រាក់'], '/returns-policy'],
            'ebook' => [['ebook', 'ebooks', 'read online', 'download', 'device', 'អេឡិចត្រូនិក', 'ឧបករណ៍'], '/account/ebooks'],
            'register' => [['create account', 'create an account', 'register', 'sign up', 'បង្កើតគណនី', 'ចុះឈ្មោះ'], '/register'],
            'account' => [['password', 'account', 'session', 'ពាក្យសម្ងាត់', 'គណនី'], '/account/security'],
            'contact' => [['contact', 'hours', 'open time', 'are you open', 'shop open', 'store open', 'open today', 'open now', 'opening time', 'closing time', 'what time do you open', 'what time do you close', 'ម៉ោងបើក', 'ទំនាក់ទំនង', 'ម៉ោង'], '/contact'],
            'thanks' => [['thank', 'thanks', 'អរគុណ'], null],
            'greeting' => [['hello', 'hi', 'hey', 'សួស្តី', 'ជំរាបសួរ'], null],
        ] as $intent => [$keywords, $link]) {
            if ($this->matches($normalized, $keywords)) {
                return $this->result($intent, __('assistant.'.$intent, ['days' => config('shop.return_window_days'), 'opens' => config('shop.support_hours.opens'), 'closes' => config('shop.support_hours.closes')]), $link);
            }
        }
        if ($this->matches($normalized, ['book', 'books', 'សៀវភៅ'])) {
            return $this->booksFor($this->text->redact($question));
        }
        $redacted = $this->text->redact($question);
        if (($answer = $this->titleLookup($redacted)) !== null) {
            return $answer;
        }
        if ($redacted !== '') {
            $hash = hash('sha256', $this->text->normalize($redacted));
            DB::statement('INSERT INTO assistant_unanswered (fingerprint, question, count, last_seen) VALUES (?, ?, 1, ?) ON CONFLICT (fingerprint) DO UPDATE SET count = assistant_unanswered.count + 1, last_seen = EXCLUDED.last_seen', [$hash, $redacted, now()]);
        }

        return $this->result('unknown', __('assistant.unknown'), handoff: true);
    }

    private function order(string $question, ?Customer $customer): array
    {
        if (! $customer || ! $customer->isVerified()) {
            return $this->result('order', __('assistant.order_signin'), '/login');
        }
        $query = Order::where('customer_id', $customer->id);
        if (preg_match('/\b(?:BK|ORD)[-\w]*\d[-\w]*\b/i', $question, $match)) {
            $query->where('order_number', $match[0]);
        } elseif (preg_match('/(?:order|ការបញ្ជាទិញ)\s*#?\s*(\d+)\b/iu', $question, $match)) {
            $query->whereKey((int) $match[1]);
        }
        $order = $query->orderByDesc('placed_at')->orderByDesc('id')->first();
        if (! $order) {
            return $this->result('order', __('assistant.order_missing'), '/account/orders');
        }

        return $this->result('order', __('assistant.order_status', ['number' => $order->order_number, 'status' => __('assistant.statuses.'.$order->status->value)]), '/account/orders/'.$order->id);
    }

    private function booksFor(string $question): array
    {
        if (preg_match('/(?:under|below|less than|ក្រោម)\s*\$?\s*0(?:\.0{1,2})?(?![\d.])/iu', $question)) {
            return $this->result('books', __('assistant.books'), '/books', suggestions: $this->refinementChips([]));
        }

        $gift = preg_match(BookQueryParser::PICKS, $this->text->normalize($question)) === 1 && $this->matches($this->text->normalize($question), ['gift', 'gifts', 'present', 'presents', 'កាដូ', 'អំណោយ']);

        return $this->books($this->parser->parse($question), text: $gift ? __('assistant.gift') : null);
    }

    /**
     * Search the catalogue with the filters. Nothing found for the text: the catalogue already retries with typo
     * tolerance (then the answer says so); still nothing: drop the text, keep the other filters, and say so.
     *
     * @param  array<string, mixed>  $filters
     */
    private function books(array $filters, string $intent = 'books', ?string $text = null, string $link = '/books'): array
    {
        $requested = BookQueryParser::sanitize($filters);
        $page = (int) ($requested['page'] ?? 1);
        $data = $this->search($requested);
        $notice = ! empty($data['search']['typo_tolerant']) ? __('assistant.notice_typo') : null;
        if ($data['data'] === [] && isset($requested['q']) && $page === 1) {
            $broader = $requested;
            unset($broader['q']);
            $data = $this->search($broader !== [] ? $broader : ['sort' => 'best_selling']);
            $notice = $data['data'] !== [] ? __('assistant.notice_broadened') : null;
        }

        $text ??= $data['data'] === [] ? __($page > 1 ? 'assistant.no_more' : 'assistant.books_none') : __('assistant.books');
        $more = (int) ($data['meta']['last_page'] ?? 1) > $page && $page < BookQueryParser::MAX_PAGE;

        return $this->result($intent, $text, $link, $data['data'], context: ['filters' => $requested], suggestions: $this->refinementChips($requested, $more), notice: $notice);
    }

    /**
     * Last try before "I could not understand": a short question with no other cue ("dune", "hary poter") is
     * most likely a title or an author, so search the catalogue for it (with the usual typo tolerance).
     * Only an answer with books counts; otherwise the question stays unanswered.
     */
    private function titleLookup(string $redacted): ?array
    {
        $words = preg_split('/\s+/u', trim($redacted), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 6 || mb_strlen(implode('', $words)) < 3) {
            return null;
        }
        $content = array_filter($words, fn (string $word) => ! in_array(mb_strtolower(trim($word, " \t?!.,'\"")), self::CHAT_WORDS, true));
        if (mb_strlen(implode('', $content)) < 3) {
            return null; // "what can you do", "are you there?": chat, not a title.
        }
        $filters = BookQueryParser::sanitize(['q' => implode(' ', $words)]);
        $data = $this->search($filters);
        if ($data['data'] === []) {
            return null;
        }
        $notice = ! empty($data['search']['typo_tolerant']) ? __('assistant.notice_typo') : null;

        return $this->result('books', __('assistant.books'), '/books', $data['data'], context: ['filters' => $filters], suggestions: $this->refinementChips($filters), notice: $notice);
    }

    /** @param  array<string, mixed>  $filters */
    private function search(array $filters): array
    {
        $query = Request::create('/api/v1/books', 'GET', $filters + ['per_page' => 5]);

        return app(BookController::class)->index($query)->response($query)->getData(true);
    }

    /**
     * One fact about one book: "who wrote Dune", "how much is The Hobbit", "is Dune in stock". The title is searched
     * like any book search (typo tolerant); nothing found means this is not that kind of question.
     */
    private function bookFact(string $normalized, ?int $lastBookId = null): ?array
    {
        if (preg_match('/^(?:tell me (?:more )?about (?:it|this|that|this book|that book|this one|that one)|tell me more|more (?:info|information|details)(?: (?:about|on) (?:it|this|that|this book|that book))?|more about (?:it|this|that|this book|that book|this one))$/u', $normalized)) {
            $last = $this->lastBook($lastBookId);
            if ($last === null) {
                return $this->result('clarify', __('assistant.which_book'));
            }
            $book = BookResource::make($last)->response(request())->getData(true)['data'];

            return $this->result('book', __('assistant.fact_more', ['title' => $book['title']]), '/books/'.$book['id'], [$book], context: ['book_id' => (int) $book['id']]);
        }
        $patterns = [
            'author' => ['/^(?:who (?:is|s) the (?:author|writer)|who wrote|who is it by)$/u', '/^(?:who (?:wrote|is the (?:author|writer) of)|(?:the )?(?:author|writer) of) (.+)$/u', '/^(?:អ្នកណា(?:ជា)?(?:អ្នក)?(?:សរសេរ|និពន្ធ)|អ្នកនិពន្ធ(?:នៃ|របស់)?)\s*(.+)$/u'],
            'price' => ['/^(?:how much (?:is|are|does|for)|what (?:is|s) the price (?:of|for)|(?:the )?price (?:of|for)|cost of) (.+?)(?: cost)?$/u', '/^តម្លៃ(?:សៀវភៅ)?\s*(.+?)(?:\s*ប៉ុន្មាន)?$/u'],
            'stock' => ['/^(?:is|are) (.+?) (?:in stock|available)$/u', '/^(?:do you have|have you got) (.+?) in stock$/u', '/^(.+?)\s*(?:មានក្នុងស្តុកទេ|មានលក់ទេ|នៅមានទេ)$/u'],
        ];
        foreach ($patterns as $fact => $regexes) {
            foreach ($regexes as $regex) {
                if (! preg_match($regex, $normalized, $match)) {
                    continue;
                }
                $title = trim(preg_replace('/^(?:the book|book|សៀវភៅ)\s+/u', '', trim($match[1] ?? 'it')));
                if (preg_match(self::POINTER, $title)) {
                    $last = $this->lastBook($lastBookId);
                    if ($last === null) {
                        return $this->result('clarify', __('assistant.which_book'));
                    }
                    $book = BookResource::make($last)->response(request())->getData(true)['data'];
                } else {
                    if (mb_strlen($title) < 2 || $this->isShopTopic($title)) {
                        return null;
                    }
                    $book = $this->search(['q' => $title, 'per_page' => 1])['data'][0] ?? null;
                    if ($book === null || ! $this->titleMatches($title, (string) $book['title'])) {
                        return null;
                    }
                }
                $name = (string) $book['title'];
                $text = match ($fact) {
                    'author' => ($book['authors'] ?? []) === []
                        ? __('assistant.fact_no_author', ['title' => $name])
                        : __('assistant.fact_author', ['title' => $name, 'authors' => implode(', ', array_column($book['authors'], 'name'))]),
                    'price' => __('assistant.fact_price', ['title' => $name, 'price' => $book['price_from_usd']]),
                    'stock' => __(! empty($book['in_stock']) ? 'assistant.fact_in_stock' : 'assistant.fact_out_of_stock', ['title' => $name]),
                };

                return $this->result('book', $text, '/books/'.$book['id'], [$book], context: ['book_id' => (int) $book['id']]);
            }
        }

        return null;
    }

    /** "is delivery available", "how much is shipping": about the shop, answered by the topic rules, not a title. */
    private function isShopTopic(string $asked): bool
    {
        $rest = preg_replace('/\b(?:delivery|deliver|shipping|ship|cash on|cash|payment|pay|khqr|bakong|ebooks?|e books?|audiobooks?|returns?|refunds?|exchange|coupons?|vouchers?|discounts?|offers?|gift wrap|wrapping|pick ?up|the shop|shop|store|to|in|on|for|my|a|the|phnom penh|provinces?|siem reap|battambang)\b|ដឹកជញ្ជូន|ទូទាត់|បង់ប្រាក់/u', ' ', $this->text->normalize($asked));

        return trim($rest) === '';
    }

    /**
     * A fact is about one book, so every word asked must be in its title, allowing a small typo per word ("hobit",
     * "mony"). A search can also match a description or category, which is fine for a list but not for a fact.
     */
    private function titleMatches(string $asked, string $title): bool
    {
        $titleWords = preg_split('/\s+/u', $this->text->normalize($title), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (preg_split('/\s+/u', $this->text->normalize($asked), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (in_array($word, ['the', 'a', 'an', 'of', 'and'], true)) {
                continue;
            }
            $allowed = Book::isKhmerWord($word) ? 0 : max(1, intdiv(mb_strlen($word), 4));
            $found = false;
            foreach ($titleWords as $candidate) {
                if ($candidate === $word || (Book::isKhmerWord($word) ? str_contains($candidate, $word) : levenshtein($word, $candidate) <= $allowed)) {
                    $found = true;
                    break;
                }
            }
            if (! $found && ! (Book::isKhmerWord($word) && str_contains($this->text->normalize($title), $word))) {
                return false;
            }
        }

        return true;
    }

    /** "books by Jane Austen", "Austen's books", "ស្នាដៃ ...": that author's books. */
    private function byAuthor(string $normalized, ?int $lastBookId = null): ?array
    {
        if (! preg_match('/^(?:more|others?|other books?|anything else)\s+(?:by|from)\s+(.{2,80})$/u', $normalized, $m)
            && ! preg_match('/^(?:more\s+)?(?:books?\s+)?(?:by\s+|from\s+)?(the same author|same author)$/u', $normalized, $m)
            && ! preg_match('/(អ្នកនិពន្ធ(?:ដដែល|នេះ))/u', $normalized, $m)
            && ! preg_match('/^(?:(?:show|find|any|list|search)\s+)?(?:me\s+)?(?:all\s+)?(?:books?|novels?|works?)\s+(?:written\s+)?(?:by|from)\s+(.{2,80})$/u', $normalized, $m)
            && ! preg_match('/^(.{2,80}?)\s+s\s+(?:books?|novels?)$/u', $normalized, $m)
            && ! preg_match('/(?:ស្នាដៃ|សៀវភៅរបស់|សៀវភៅដោយ|និពន្ធដោយ)\s*(.{2,80})$/u', $normalized, $m)) {
            return null;
        }
        $name = trim($m[1]);
        if (preg_match('/^(?:(?:this|that|the same|the|same) (?:author|writer)|same author|him|her|them)$|^អ្នកនិពន្ធ(?:ដដែល|នេះ)$/u', $name)) {
            $last = $this->lastBook($lastBookId);
            $author = $last?->authors->first();
            if ($author === null) {
                return $this->result('clarify', __('assistant.which_book'));
            }

            return $this->books(['author_id' => $author->id], 'author', __('assistant.author', ['name' => $author->name]), '/authors/'.$author->id);
        }
        $author = Author::query()
            ->whereRaw("replace(authors.name, chr(8203), '') ILIKE ?", ['%'.addcslashes($name, '%_\\').'%'])
            ->whereHas('books', fn (Builder $b) => $b->visible())
            ->withCount(['books as visible_books' => fn (Builder $b) => $b->visible()])
            ->orderByDesc('visible_books')
            ->first();

        return $author
            ? $this->books(['author_id' => $author->id], 'author', __('assistant.author', ['name' => $author->name]), '/authors/'.$author->id)
            : null;
    }

    /** "books like The Hobbit", "similar to ...", "ដូច ...": the book's related books (series, also bought, author...). */
    private function similarTo(string $normalized, ?int $lastBookId = null): ?array
    {
        if (! preg_match('/^(?:something|anything|books?|more|show me)\s+(?:similar|like (?:it|this|that))$/u', $normalized, $m)
            && ! preg_match('/(?:^|\s)(?:books?|novels?|something|anything|reads?|stories|more)\s+(?:like|similar to)\s+(.{2,120})$/u', $normalized, $m)
            && ! preg_match('/^(?:similar to|like)\s+(.{2,120})$/u', $normalized, $m)
            && ! preg_match('/(?:ដូច(?:ជា)?|ស្រដៀង(?:នឹង)?)\s*(.{2,120})$/u', $normalized, $m)) {
            return null;
        }
        $title = trim($m[1] ?? 'it');
        if (preg_match(self::POINTER, $title)) {
            $book = $this->lastBook($lastBookId);
            if ($book === null) {
                return $this->result('clarify', __('assistant.which_book'));
            }

            return $this->similarFor($book);
        }
        $book = Book::query()->visible()->search($title)->orderByRelevance($title)->first();
        if (! $book && ($words = Book::typoSearchWords($title)) !== []) {
            $book = Book::query()->visible()->typoSearch($words)->orderByTypoSimilarity($words)->first();
        }
        if (! $book) {
            return null;
        }

        return $this->similarFor($book);
    }

    /** The book's related books (series, also bought, author, topic), remembered as the book "it" means next. */
    private function similarFor(Book $book): array
    {
        $ids = app(RecommendationService::class)->getRecommendedIdsForBook($book, 5);
        $cards = Book::query()->forCards()->whereIn('books.id', $ids)->get()->keyBy('id');
        // As plain arrays (resolve() keeps nested resources as objects), like the search results.
        $books = BookResource::collection(collect($ids)->map(fn ($id) => $cards->get($id))->filter()->values())->response(request())->getData(true)['data'];

        return $this->result('similar', __('assistant.similar', ['title' => $book->title]), '/books/'.$book->id, $books, context: ['book_id' => $book->id]);
    }

    /** The visible book the last answer was about, or null (hidden, deleted or never sent). */
    private function lastBook(?int $id): ?Book
    {
        return $id === null ? null : Book::query()->forCards()->find($id);
    }

    /**
     * Follow-ups for a book list that the refinement parser understands, skipping filters already in use.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function refinementChips(array $filters, bool $more = false): array
    {
        $chips = $more ? ['more'] : [];
        if (! isset($filters['max_price'])) {
            $chips[] = 'under_10';
        }
        if (! isset($filters['language'])) {
            $chips[] = 'in_khmer';
        }
        if (! isset($filters['has_ebook']) && ! isset($filters['format'])) {
            $chips[] = 'ebooks_only';
        }
        if (($filters['sort'] ?? null) !== 'best_selling') {
            $chips[] = 'best_sellers';
        }

        return array_map(fn ($chip) => __('assistant.chips.'.$chip), array_slice($chips, 0, 4));
    }

    private function matches(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (preg_match('/[a-z]/', $word)) {
                if (preg_match('/(?<![a-z])'.preg_quote($word, '/').'(?![a-z])/u', $text)) {
                    return true;
                }
            } elseif (str_contains($text, $word)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>|null  $suggestions  null = the starter chips (minus the one for this intent) */
    private function result(string $intent, string $text, ?string $link = null, array $books = [], bool $handoff = false, ?array $context = null, ?array $suggestions = null, ?string $notice = null): array
    {
        $suggestions ??= array_values(array_map(
            fn ($chip) => __('assistant.chips.'.$chip),
            array_filter(self::STARTER_CHIPS, fn ($chip) => ! in_array($intent, [$chip, $chip === 'track_order' ? 'order' : $chip], true)),
        ));

        return compact('intent', 'text', 'link', 'books', 'handoff', 'context', 'suggestions', 'notice');
    }
}
