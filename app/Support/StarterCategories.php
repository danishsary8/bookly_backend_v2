<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The starter category tree (owner 2026-11-05: every kind of book; staff can rename, move or add more later).
 * Installing it never removes or renames an existing category: a category whose slug is already there is reused
 * (and placed under its parent only if it has none yet), everything else is added. Categories that are not in this
 * list stay where they are.
 */
class StarterCategories
{
    /** @var array<string, array{name: string, icon: string, children: array<string, string>}> slug => parent */
    public const TREE = [
        'fiction' => ['name' => 'Fiction', 'icon' => 'book-open', 'children' => [
            'literary-fiction' => 'Literary fiction', 'classics' => 'Classics', 'romance' => 'Romance', 'fantasy' => 'Fantasy',
            'science-fiction' => 'Science fiction', 'mystery' => 'Mystery & thriller', 'horror' => 'Horror',
            'historical-fiction' => 'Historical fiction', 'adventure' => 'Adventure', 'short-stories' => 'Short stories', 'poetry' => 'Poetry',
        ]],
        'khmer-books' => ['name' => 'Khmer books', 'icon' => 'languages', 'children' => [
            'khmer-novels' => 'Khmer novels', 'khmer-short-stories' => 'Khmer short stories', 'khmer-poetry' => 'Khmer poetry',
            'khmer-folktales' => 'Khmer folktales', 'khmer-history-culture' => 'Khmer history & culture',
        ]],
        'self-help' => ['name' => 'Self-help & growth', 'icon' => 'sprout', 'children' => [
            'self-improvement' => 'Self-improvement', 'personal-development' => 'Personal development', 'productivity' => 'Productivity',
            'psychology' => 'Psychology', 'mindfulness' => 'Mindfulness', 'relationships' => 'Relationships',
        ]],
        'business' => ['name' => 'Business & money', 'icon' => 'briefcase', 'children' => [
            'entrepreneurship' => 'Entrepreneurship', 'leadership' => 'Leadership', 'marketing' => 'Marketing & sales',
            'finance-investing' => 'Finance & investing', 'economics' => 'Economics',
        ]],
        'non-fiction' => ['name' => 'Non-fiction', 'icon' => 'landmark', 'children' => [
            'history' => 'History', 'biography' => 'Biography & memoir', 'science' => 'Science', 'philosophy' => 'Philosophy',
            'society-politics' => 'Society & politics', 'religion' => 'Religion & spirituality', 'health' => 'Health & fitness',
            'cooking' => 'Cooking', 'travel' => 'Travel', 'true-crime' => 'True crime',
        ]],
        'comics-manga' => ['name' => 'Comics & manga', 'icon' => 'zap', 'children' => [
            'manga' => 'Manga', 'comics' => 'Comics', 'manhwa-webtoon' => 'Manhwa & webtoon', 'graphic-novels' => 'Graphic novels',
        ]],
        'kids' => ['name' => 'Kids', 'icon' => 'baby', 'children' => [
            'baby-toddler' => 'Baby & toddler (0–3)', 'picture-books' => 'Picture books (3–7)', 'early-readers' => 'Early readers (5–8)',
            'middle-grade' => 'Middle grade (8–12)', 'activity-books' => 'Activity & colouring',
        ]],
        'young-adult' => ['name' => 'Young adult', 'icon' => 'sparkles', 'children' => [
            'ya-fiction' => 'YA fiction', 'ya-fantasy' => 'YA fantasy', 'ya-romance' => 'YA romance',
        ]],
        // Education (owner 2026-11-11): school subjects and language books only; grades live on each book (school_grade).
        'education' => ['name' => 'Education', 'icon' => 'graduation-cap', 'children' => [
            'mathematics' => 'Mathematics', 'physics' => 'Physics', 'chemistry' => 'Chemistry', 'biology' => 'Biology',
            'world-history' => 'World history', 'geography' => 'Geography', 'english-books' => 'English books (Oxford, Cambridge…)',
            'language-learning' => 'Language learning',
        ]],
        'arts-hobbies' => ['name' => 'Arts & hobbies', 'icon' => 'palette', 'children' => [
            'art-design' => 'Art & design', 'photography' => 'Photography', 'music' => 'Music', 'crafts' => 'Crafts & DIY', 'sports' => 'Sports',
        ]],
    ];

    /** @var array<string, array{km: string, zh: string}> */
    public const TRANSLATIONS = [
        'fiction' => ['km' => 'ប្រលោមលោក', 'zh' => '小说与文学'],
        'literary-fiction' => ['km' => 'ប្រលោមលោកអក្សរសិល្ប៍', 'zh' => '文学小说'],
        'classics' => ['km' => 'សៀវភៅបុរាណល្បីៗ', 'zh' => '经典名著'],
        'romance' => ['km' => 'ប្រលោមលោកមនោសញ្ចេតនា', 'zh' => '言情小说'],
        'fantasy' => ['km' => 'ប្រលោមលោកវេទមន្ត', 'zh' => '奇幻小说'],
        'science-fiction' => ['km' => 'ប្រលោមលោកវិទ្យាសាស្ត្រ', 'zh' => '科幻小说'],
        'mystery' => ['km' => 'ប្រលោមលោកស៊ើបអង្កេត', 'zh' => '悬疑推理'],
        'horror' => ['km' => 'ប្រលោមលោករន្ធត់', 'zh' => '惊悚恐怖'],
        'historical-fiction' => ['km' => 'ប្រលោមលោកប្រវត្តិសាស្ត្រ', 'zh' => '历史小说'],
        'adventure' => ['km' => 'ប្រលោមលោកផ្សងព្រេង', 'zh' => '冒险小说'],
        'short-stories' => ['km' => 'រឿងខ្លីៗ', 'zh' => '短篇小说'],
        'poetry' => ['km' => 'កំណាព្យ', 'zh' => '诗歌'],
        'khmer-books' => ['km' => 'សៀវភៅភាសាខ្មែរ', 'zh' => '柬文图书'],
        'khmer-novels' => ['km' => 'ប្រលោមលោកខ្មែរ', 'zh' => '柬文小说'],
        'khmer-short-stories' => ['km' => 'រឿងខ្លីខ្មែរ', 'zh' => '柬文短篇故事'],
        'khmer-poetry' => ['km' => 'កំណាព្យខ្មែរ', 'zh' => '柬文诗歌'],
        'khmer-folktales' => ['km' => 'រឿងព្រេងខ្មែរ', 'zh' => '柬埔寨民间故事'],
        'khmer-history-culture' => ['km' => 'ប្រវត្តិសាស្ត្រ និងវប្បធម៌ខ្មែរ', 'zh' => '柬埔寨历史与文化'],
        'self-help' => ['km' => 'ការអភិវឌ្ឍខ្លួន', 'zh' => '励志与成长'],
        'self-improvement' => ['km' => 'ការកែលម្អខ្លួន', 'zh' => '自我提升'],
        'personal-development' => ['km' => 'ការអភិវឌ្ឍបុគ្គលិកលក្ខណៈ', 'zh' => '个人成长'],
        'productivity' => ['km' => 'ប្រសិទ្ធភាពការងារ', 'zh' => '效率与时间管理'],
        'psychology' => ['km' => 'ចិត្តវិទ្យា', 'zh' => '心理学'],
        'mindfulness' => ['km' => 'សមាធិ និងសតិ', 'zh' => '正念与冥想'],
        'relationships' => ['km' => 'ទំនាក់ទំនង', 'zh' => '人际与情感'],
        'business' => ['km' => 'ធុរកិច្ច និងហិរញ្ញវត្ថុ', 'zh' => '商业与理财'],
        'entrepreneurship' => ['km' => 'សហគ្រិនភាព', 'zh' => '创业管理'],
        'leadership' => ['km' => 'ភាពជាអ្នកដឹកនាំ', 'zh' => '领导力'],
        'marketing' => ['km' => 'ទីផ្សារ និងការលក់', 'zh' => '市场营销'],
        'finance-investing' => ['km' => 'ហិរញ្ញវត្ថុ និងការវិនិយោគ', 'zh' => '理财与投资'],
        'economics' => ['km' => 'សេដ្ឋកិច្ច', 'zh' => '经济学'],
        'non-fiction' => ['km' => 'សៀវភៅចំណេះដឹងទូទៅ', 'zh' => '社科纪实'],
        'history' => ['km' => 'ប្រវត្តិសាស្ត្រ', 'zh' => '历史'],
        'biography' => ['km' => 'ជីវប្រវត្តិ', 'zh' => '人物传记'],
        'science' => ['km' => 'វិទ្យាសាស្ត្រ', 'zh' => '科普'],
        'philosophy' => ['km' => 'ទស្សនវិជ្ជា', 'zh' => '哲学'],
        'society-politics' => ['km' => 'សង្គម និងនយោបាយ', 'zh' => '社会与政治'],
        'religion' => ['km' => 'សាសនា និងផ្លូវចិត្ត', 'zh' => '宗教与心灵'],
        'health' => ['km' => 'សុខភាព និងកាយសម្បទា', 'zh' => '健康与健身'],
        'cooking' => ['km' => 'ម្ហូបអាហារ និងការចម្អិន', 'zh' => '美食烹饪'],
        'travel' => ['km' => 'ទេសចរណ៍', 'zh' => '旅行指南'],
        'true-crime' => ['km' => 'សំណុំរឿងពិត', 'zh' => '真实罪案'],
        'comics-manga' => ['km' => 'សៀវភៅតុក្កតា និងម៉ាំងហ្គា', 'zh' => '漫画绘本'],
        'manga' => ['km' => 'ម៉ាំងហ្គា', 'zh' => '日本漫画'],
        'comics' => ['km' => 'សៀវភៅតុក្កតា', 'zh' => '欧美漫画'],
        'manhwa-webtoon' => ['km' => 'ម៉ាន់វ៉ា និងវេបធូន', 'zh' => '韩漫与条漫'],
        'graphic-novels' => ['km' => 'ប្រលោមលោករូបភាព', 'zh' => '图像小说'],
        'kids' => ['km' => 'សៀវភៅកុមារ', 'zh' => '少儿读物'],
        'baby-toddler' => ['km' => 'ទារក និងកុមារតូច (០–៣ ឆ្នាំ)', 'zh' => '婴幼儿启蒙（0–3 岁）'],
        'picture-books' => ['km' => 'សៀវភៅរូបភាព (៣–៧ ឆ្នាំ)', 'zh' => '儿童绘本（3–7 岁）'],
        'early-readers' => ['km' => 'កុមារចាប់ផ្តើមអាន (៥–៨ ឆ្នាំ)', 'zh' => '桥梁书（5–8 岁）'],
        'middle-grade' => ['km' => 'កុមារវ័យកណ្តាល (៨–១២ ឆ្នាំ)', 'zh' => '少儿读物（8–12 岁）'],
        'activity-books' => ['km' => 'សៀវភៅល្បែង និងផាត់ពណ៌', 'zh' => '游戏与涂色书'],
        'young-adult' => ['km' => 'សៀវភៅយុវវ័យ', 'zh' => '青春文学'],
        'ya-fiction' => ['km' => 'ប្រលោមលោកយុវវ័យ', 'zh' => '青春小说'],
        'ya-fantasy' => ['km' => 'ប្រលោមលោកវេទមន្តយុវវ័យ', 'zh' => '青春奇幻'],
        'ya-romance' => ['km' => 'ប្រលោមលោកស្នេហាយុវវ័យ', 'zh' => '青春言情'],
        'education' => ['km' => 'ការអប់រំ និងសិក្សា', 'zh' => '教育与学习'],
        'mathematics' => ['km' => 'គណិតវិទ្យា', 'zh' => '数学'],
        'physics' => ['km' => 'រូបវិទ្យា', 'zh' => '物理'],
        'chemistry' => ['km' => 'គីមីវិទ្យា', 'zh' => '化学'],
        'biology' => ['km' => 'ជីវវិទ្យា', 'zh' => '生物'],
        'world-history' => ['km' => 'ប្រវត្តិសាស្ត្រពិភពលោក', 'zh' => '世界历史'],
        'geography' => ['km' => 'ភូមិសាស្ត្រ', 'zh' => '地理'],
        'english-books' => ['km' => 'សៀវភៅភាសាអង់គ្លេស (Oxford, Cambridge…)', 'zh' => '英语教材（牛津、剑桥等）'],
        'language-learning' => ['km' => 'ការរៀនភាសា', 'zh' => '语言学习'],
        'arts-hobbies' => ['km' => 'សិល្បៈ និងចំណូលចិត្ត', 'zh' => '艺术与生活'],
        'art-design' => ['km' => 'សិល្បៈ និងការរចនា', 'zh' => '艺术与设计'],
        'photography' => ['km' => 'ការថតរូប', 'zh' => '摄影'],
        'music' => ['km' => 'តន្ត្រី', 'zh' => '音乐'],
        'crafts' => ['km' => 'សិប្បកម្ម និង DIY', 'zh' => '手工与 DIY'],
        'sports' => ['km' => 'កីឡា', 'zh' => '体育运动'],
    ];

    /** Adds what is missing. Safe to run again. Returns how many categories were added. */
    public static function install(): int
    {
        $added = 0;
        $now = now();
        $hasTranslations = Schema::hasColumns('categories', ['name_km', 'name_zh']);
        $parentOrder = 0;
        foreach (self::TREE as $parentSlug => $parent) {
            $parentOrder += 10;
            $parentId = self::ensure($parentSlug, $parent['name'], null, $parentOrder, $parent['icon'], $now, $added, $hasTranslations);
            $childOrder = 0;
            foreach ($parent['children'] as $slug => $name) {
                $childOrder += 10;
                self::ensure($slug, $name, $parentId, $childOrder, null, $now, $added, $hasTranslations);
            }
        }

        return $added;
    }

    /** Fills missing Khmer and Chinese names on existing starter categories without creating rows or overriding staff edits. */
    public static function backfillTranslations(): void
    {
        if (! Schema::hasColumns('categories', ['name_km', 'name_zh'])) {
            return;
        }

        $now = now();
        foreach (self::TRANSLATIONS as $slug => $labels) {
            DB::table('categories')->where('slug', $slug)->whereNull('name_km')
                ->update(['name_km' => $labels['km'], 'updated_at' => $now]);
            DB::table('categories')->where('slug', $slug)->whereNull('name_zh')
                ->update(['name_zh' => $labels['zh'], 'updated_at' => $now]);
        }
    }

    private static function ensure(string $slug, string $name, ?int $parentId, int $order, ?string $icon, $now, int &$added, bool $hasTranslations): int
    {
        $labels = $hasTranslations ? (self::TRANSLATIONS[$slug] ?? null) : null;
        $existing = DB::table('categories')->where('slug', $slug)->first();
        if ($existing !== null) {
            $changes = [];
            // Only fill gaps: never rename, never move a category staff already placed, never re-parent a top-level one
            // that has children of its own (the tree stays two levels).
            if ($parentId !== null && property_exists($existing, 'parent_id') && $existing->parent_id === null && $existing->id !== $parentId
                && ! DB::table('categories')->where('parent_id', $existing->id)->exists()) {
                $changes['parent_id'] = $parentId;
                $changes['sort_order'] = $order;
            }
            if ($icon !== null && property_exists($existing, 'icon') && $existing->icon === null) {
                $changes['icon'] = $icon;
            }
            if ($labels !== null && property_exists($existing, 'name_km') && $existing->name_km === null) {
                $changes['name_km'] = $labels['km'];
            }
            if ($labels !== null && property_exists($existing, 'name_zh') && $existing->name_zh === null) {
                $changes['name_zh'] = $labels['zh'];
            }
            if (property_exists($existing, 'deleted_at') && $existing->deleted_at !== null) {
                $changes['deleted_at'] = null;
            }
            if ($changes !== []) {
                DB::table('categories')->where('id', $existing->id)->update([...$changes, 'updated_at' => $now]);
            }

            return (int) $existing->id;
        }
        $added++;

        return (int) DB::table('categories')->insertGetId([
            'name' => $name,
            ...($labels !== null ? ['name_km' => $labels['km'], 'name_zh' => $labels['zh']] : []),
            'slug' => $slug,
            'parent_id' => $parentId,
            'sort_order' => $order,
            'icon' => $icon,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
