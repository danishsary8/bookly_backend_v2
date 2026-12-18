<?php

namespace App\Services\Assistant;

use App\Models\Category;

class BookQueryParser
{
    private const KHMER_DIGITS = ['០' => '0', '១' => '1', '២' => '2', '៣' => '3', '៤' => '4', '៥' => '5', '៦' => '6', '៧' => '7', '៨' => '8', '៩' => '9'];

    /** Filters the helper keeps between messages, in this order (see sanitize). */
    private const CONTEXT_KEYS = ['q', 'category_id', 'author_id', 'max_price', 'language', 'format', 'has_ebook', 'sort', 'level', 'school_grade', 'age', 'page'];

    /** "show more": the next page of the same search, up to this page. */
    public const MAX_PAGE = 20;

    /** "for a 10 year old", "my 7-year-old", "age 12", "អាយុ ៨ ឆ្នាំ" (after normalising: hyphens are spaces, digits ASCII). */
    private const AGE = '/\\b(\\d{1,2})\\s*(?:years?|yrs?|yo)(?:\\s*olds?)?\\b|\\bages?\\s*(\\d{1,2})\\b|អាយុ\\s*(\\d{1,2})(?:\\s*ឆ្នាំ)?/u';

    /** A gift or "something to read": no topic, so the best sellers. */
    public const PICKS = '/\\b(?:gifts?|presents?|something (?:good )?to read|what (?:should|can|do) i read|what to read|anything good)\\b|កាដូ|អំណោយ/u';

    private const GIFT_FOR = '/\\bfor\\s+(?:my\\s+)?(?:mom|mum|mother|dad|father|parents?|friends?|wife|husband|son|daughter|sister|brother|girlfriend|boyfriend|teacher|him|her|grandma|grandpa|grandmother|grandfather|boss|colleague)\\b/u';

    /** Words that only refine the last search ("cheaper ones", "in Khmer please"); anything else is a new question. */
    private const REFINEMENTS = [
        'price' => '/(?:under|below|less than|ក្រោម)\s*\$?\s*\d+(?:\.\d{1,2})?\s*\$?/u',
        'cheaper' => '/\b(?:cheaper|cheap|less expensive|lower price|lower priced)\b|ថោកជាង|ថោក/u',
        'language' => '/\b(?:khmer|english)\b|ភាសាខ្មែរ|ខ្មែរ|ភាសាអង់គ្លេស|អង់គ្លេស/u',
        'format' => '/\b(?:e ?books?|paperbacks?|hardcovers?|audiobooks?)\b|សៀវភៅអេឡិចត្រូនិក/u',
        'sort' => '/\b(?:newest|latest|new ones|new arrivals?|best ?sellers?|best selling|popular|top rated|highest rated|best rated|highly rated|cheapest|lowest price)\b|សៀវភៅថ្មី|លក់ដាច់|ពេញនិយម|ថ្មី/u',
        'age' => self::AGE,
        'more' => '/\b(?:show more|more please|more|next page|next|others|other ones|anything else)\b|បន្ថែមទៀត|បន្ថែម|ទៀត/u',
    ];

    private const FILLER = '/\b(?:only|ones?|those|these|them|please|some|any|books?|me|show|give|and|also|what|how|about|with|in|the|a|an|just|instead|more|even|now|ok|okay|one|i|want|need|but|for|my|a)\b|សូម|ចុះ|វិញ|បង្ហាញ|សៀវភៅ|តែ|ខ្លះ|\$/u';

    /**
     * The last search's filters changed by a follow-up such as "cheaper ones", "in Khmer" or "ebooks only", or null
     * when the question is something else. "Cheaper" without a price means 70% of the last price limit, or under $10.
     *
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>|null
     */
    public function parseRefinement(string $question, array $previous): ?array
    {
        $previous = self::sanitize($previous);
        if ($previous === []) {
            return null;
        }
        $text = strtr(app(QuestionText::class)->normalize($question), self::KHMER_DIGITS);
        $rest = $text;
        $hits = [];
        foreach (self::REFINEMENTS as $kind => $pattern) {
            if (preg_match($pattern, $rest)) {
                $hits[$kind] = true;
                $rest = preg_replace($pattern, ' ', $rest);
            }
        }
        if ($hits === [] || trim(preg_replace(self::FILLER, ' ', $rest)) !== '') {
            return null;
        }

        $parsed = $this->parse($question);
        unset($parsed['per_page'], $parsed['q']);
        if (isset($parsed['has_ebook'])) {
            unset($previous['format']);
        }
        if (isset($parsed['format'])) {
            unset($previous['has_ebook']);
        }
        $merged = array_merge($previous, $parsed);
        // "show more" turns the page; any other refinement is a changed search, so it starts again at page 1.
        if (isset($hits['more'])) {
            $merged['page'] = min(self::MAX_PAGE, (int) ($previous['page'] ?? 1) + 1);
        } else {
            unset($merged['page']);
        }
        if (isset($hits['cheaper']) && ! isset($parsed['max_price'])) {
            $merged['max_price'] = isset($previous['max_price'])
                ? number_format(floor((float) $previous['max_price'] * 70) / 100, 2, '.', '')
                : '10.00';
        }

        return self::sanitize($merged);
    }

    /**
     * Keep only filters the catalogue understands, with safe values: the client sends these back with its next
     * question, so they are never trusted as they come.
     *
     * @return array<string, mixed>
     */
    public static function sanitize(mixed $filters): array
    {
        if (! is_array($filters)) {
            return [];
        }
        $clean = [];
        foreach (self::CONTEXT_KEYS as $key) {
            $value = $filters[$key] ?? null;
            if ($value === null || is_array($value) || is_object($value)) {
                continue;
            }
            $value = match ($key) {
                'q' => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 200) : null,
                'category_id', 'author_id' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
                'max_price' => is_numeric($value) && is_finite((float) $value) ? number_format(min(100000, max(0, (float) $value)), 2, '.', '') : null,
                'language' => in_array($value, ['Khmer', 'English'], true) ? $value : null,
                'format' => in_array($value, ['paperback', 'hardcover', 'audiobook'], true) ? $value : null,
                'has_ebook' => in_array($value, [true, 1, '1'], true) ? 1 : null,
                'sort' => in_array($value, ['best_selling', 'newest', 'price_asc', 'rating'], true) ? $value : null,
                'level' => is_string($value) && preg_match('/^[ABC][12]$/', $value) ? $value : null,
                'school_grade' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: null,
                'page' => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_PAGE]]) ?: null,
                'age' => ($age = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 18]])) === false ? null : $age,
            };
            if ($value !== null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /** A book id sent back in the context ("who wrote it"): a positive integer, or null. Visibility is checked by the caller. */
    public static function bookId(mixed $value): ?int
    {
        if (is_array($value) || is_object($value) || $value === null) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /** Parse only filters supported by the existing catalogue endpoint. */
    public function parse(string $question): array
    {
        $text = app(QuestionText::class)->normalize($question);
        $text = strtr($text, self::KHMER_DIGITS);
        $filters = ['per_page' => 5];
        if (preg_match('/(?:under|below|less than|ក្រោម)\s*\$?\s*(\d+(?:\.\d{1,2})?)/u', $text, $match)) {
            [$whole, $fraction] = array_pad(explode('.', $match[1], 2), 2, '');
            $cents = min(100000000, (int) $whole * 100 + (int) str_pad($fraction, 2, '0'));
            $filters['max_price'] = number_format(max(0, $cents - 1) / 100, 2, '.', '');
            $text = str_replace($match[0], ' ', $text);
        }
        if (preg_match('/(?:grade|ថ្នាក់ទី|ថ្នាក់)\s*(1[0-2]|[1-9])\b/u', $text, $match)) {
            $filters['school_grade'] = (int) $match[1];
            $text = str_replace($match[0], ' ', $text);
        }
        if (preg_match(self::AGE, $text, $match)) {
            $age = (int) ($match[1] !== '' ? $match[1] : (($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '')));
            if ($age <= 18) {
                $filters['age'] = $age;
            }
            $text = str_replace($match[0], ' ', $text);
        }
        if (preg_match('/\b([abc][12])\b/u', $text, $match)) {
            $filters['level'] = strtoupper($match[1]);
            $text = str_replace($match[0], ' ', $text);
        }
        if (preg_match('/\b(?:ebook|e book|ebooks)\b|សៀវភៅអេឡិចត្រូនិក/u', $text, $match)) {
            $filters['has_ebook'] = 1;
            $text = str_replace($match[0], ' ', $text);
        } elseif (preg_match('/\b(?:paperback|hardcover|audiobook)\b/u', $text, $match)) {
            $filters['format'] = $match[0];
            $text = str_replace($match[0], ' ', $text);
        }
        $categories = Category::query()->get(['id', 'name', 'slug'])->sortByDesc(fn ($category) => mb_strlen($category->name));
        $aliases = ['ប្រលោមលោកខ្មែរ' => 'khmer-novels', 'តុក្កតា' => 'manga', 'ប្រលោមលោក' => 'fiction', 'សៀវភៅកុមារ' => 'kids', 'comics' => 'comics-manga'];
        foreach ($aliases as $word => $slug) {
            if (str_contains($text, $word) && ($category = $categories->firstWhere('slug', $slug))) {
                $filters['category_id'] = $category->id;
                $text = str_replace($word, ' ', $text);
                break;
            }
        }
        if (! isset($filters['category_id'])) {
            foreach ($categories as $category) {
                $name = app(QuestionText::class)->normalize($category->name);
                if (mb_strlen($name) >= 3 && preg_match('/(?<![a-z0-9])'.preg_quote($name, '/').'(?![a-z0-9])/u', $text)) {
                    $filters['category_id'] = $category->id;
                    $text = str_replace($name, ' ', $text);
                    break;
                }
            }
        }
        if (preg_match('/\bkhmer\b|ភាសាខ្មែរ|ខ្មែរ/u', $text, $match)) {
            $filters['language'] = 'Khmer';
            $text = str_replace($match[0], ' ', $text);
        } elseif (preg_match('/\benglish\b/u', $text) && ! str_contains($text, 'english file')) {
            $filters['language'] = 'English';
            $text = preg_replace('/\benglish\b/u', ' ', $text);
        }
        if (preg_match(self::PICKS, $text, $match)) {
            $picks = true;
            $text = preg_replace(self::GIFT_FOR, ' ', str_replace($match[0], ' ', $text));
        }
        // Request words, not what to look for ("can you show me some books about space"). "of" and "and" stay: titles use them.
        $text = preg_replace('/\b(?:find|search|show|me|for|books|book|please|a|an|the|recommend|some|good|about|on|i|want|need|looking|can|could|you|do|have|has|any|get|give|is|are|there|something|anything|novel|novels|read|my|available|availability|sell|sold|someone|somebody)\b|អំពី/u', ' ', $text);
        if (preg_match('/\b(?:cheap|cheapest|budget|affordable|inexpensive|lowest price|low price)\b/u', $text, $match)) {
            $filters['sort'] = 'price_asc';
            $text = str_replace($match[0], ' ', $text);
        } elseif (preg_match('/\b(?:top rated|highest rated|best rated|highly rated|best reviewed)\b/u', $text, $match)) {
            $filters['sort'] = 'rating';
            $text = str_replace($match[0], ' ', $text);
        } elseif (preg_match('/\b(?:best\s*sellers?|bestsellers?|popular)\b|លក់ដាច់|ពេញនិយម/u', $text, $match)) {
            $filters['sort'] = 'best_selling';
            $text = str_replace($match[0], ' ', $text);
        } elseif (preg_match('/\b(?:new\s*arrivals?|newest|latest)\b|សៀវភៅថ្មី/u', $text, $match)) {
            $filters['sort'] = 'newest';
            $text = str_replace($match[0], ' ', $text);
        }
        if (($picks ?? false) && ! isset($filters['sort'])) {
            $filters['sort'] = 'best_selling';
        }
        $text = str_replace(['សៀវភៅ', 'សូម', 'ស្វែងរក', 'ណែនាំ'], ' ', $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        if ($text !== '') {
            $filters['q'] = mb_substr($text, 0, 200);
        }

        return $filters;
    }
}
