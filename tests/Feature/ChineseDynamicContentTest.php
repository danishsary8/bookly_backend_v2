<?php

namespace Tests\Feature;

use App\Enums\BookFormat;
use App\Models\Book;
use App\Models\BookVariant;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Offer;
use App\Support\StarterCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ActsAsStaff;
use Tests\TestCase;

class ChineseDynamicContentTest extends TestCase
{
    use ActsAsStaff, RefreshDatabase;

    public function test_starter_categories_install_khmer_and_chinese_names_and_staff_can_edit_them(): void
    {
        StarterCategories::install();

        $fiction = Category::where('slug', 'fiction')->firstOrFail();
        $this->assertSame('ប្រលោមលោក', $fiction->name_km);
        $this->assertSame('小说与文学', $fiction->name_zh);

        $admin = $this->asToken($this->staffToken(admin: true));
        $created = $admin->postJson('/api/v1/staff/categories', [
            'name' => 'Cambodian Cuisine',
            'name_km' => 'ម្ហូបខ្មែរ',
            'name_zh' => '柬埔寨美食',
            'icon' => 'utensils',
        ])->assertCreated()->json('data');

        $this->assertSame('ម្ហូបខ្មែរ', $created['name_km']);
        $this->assertSame('柬埔寨美食', $created['name_zh']);

        $book = Book::factory()->create(['title' => 'Taste of Phnom Penh']);
        BookVariant::factory()->for($book)->create(['format' => BookFormat::Paperback, 'stock_quantity' => 5]);
        $book->categories()->sync([$created['id']]);

        $this->getJson('/api/v1/categories?tree=1')
            ->assertOk()
            ->assertJsonFragment([
                'slug' => 'cambodian-cuisine',
                'name' => 'Cambodian Cuisine',
                'name_km' => 'ម្ហូបខ្មែរ',
                'name_zh' => '柬埔寨美食',
            ]);

        $this->getJson('/api/v1/books?q='.urlencode('柬埔寨美食'))
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Taste of Phnom Penh');

        $this->getJson('/api/v1/search/suggest?q='.urlencode('柬埔寨美食'))
            ->assertOk()
            ->assertJsonPath('data.categories.0.name_zh', '柬埔寨美食');
    }

    public function test_collections_promotions_and_gifts_store_and_expose_optional_chinese_fields(): void
    {
        $book = Book::factory()->create(['title' => 'Rainy Night Reading']);
        $variant = BookVariant::factory()->for($book)->create([
            'format' => BookFormat::Paperback,
            'price_usd' => '12.00',
            'stock_quantity' => 10,
        ]);

        $adminToken = $this->staffToken(admin: true);

        $collection = $this->asToken($adminToken)->postJson('/api/v1/staff/collections', [
            'title_en' => 'Rainy Season Reads',
            'title_km' => 'សៀវភៅរដូវវស្សា',
            'title_zh' => '雨季精选书单',
            'description_en' => 'Cozy books for rainy afternoons.',
            'description_km' => 'សៀវភៅល្អៗសម្រាប់ថ្ងៃភ្លៀង។',
            'description_zh' => '适合雨天午后静读的精选好书。',
            'is_active' => true,
            'books' => [$book->id],
        ])->assertCreated()->json('data');

        $this->assertSame('雨季精选书单', $collection['title_zh']);
        $this->assertSame('适合雨天午后静读的精选好书。', $collection['description_zh']);

        $this->getJson('/api/v1/collections/live')
            ->assertOk()
            ->assertJsonPath('data.0.title_zh', '雨季精选书单')
            ->assertJsonPath('data.0.description_zh', '适合雨天午后静读的精选好书。');

        $this->asToken($adminToken)->getJson('/api/v1/staff/collections?q='.urlencode('雨季'))
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'rainy-season-reads');

        $promotion = $this->asToken($adminToken)->postJson('/api/v1/staff/promotions', [
            'title_en' => 'Mid-Year Book Fair',
            'title_km' => 'ពិព័រណ៍សៀវភៅពាក់កណ្តាលឆ្នាំ',
            'title_zh' => '年中图书特惠',
            'body_en' => 'Enjoy special savings across popular titles.',
            'body_zh' => '精选热门好书限时特惠。',
            'cta_label_en' => 'Browse deals',
            'cta_label_zh' => '立即选购',
            'cta_url' => '/books',
            'is_active' => true,
        ])->assertCreated()->json('data');

        $this->assertSame('年中图书特惠', $promotion['title_zh']);
        $this->assertSame('精选热门好书限时特惠。', $promotion['body_zh']);
        $this->assertSame('立即选购', $promotion['cta_label_zh']);

        $this->getJson('/api/v1/promotions/current')
            ->assertOk()
            ->assertJsonPath('data.title_zh', '年中图书特惠')
            ->assertJsonPath('data.body_zh', '精选热门好书限时特惠。')
            ->assertJsonPath('data.cta_label_zh', '立即选购');

        $gift = $this->asToken($adminToken)->postJson('/api/v1/staff/gifts', [
            'name_en' => 'Canvas Tote Bag',
            'name_km' => 'កាបូបក្រណាត់',
            'name_zh' => '精装帆布袋',
            'stock' => 20,
            'is_active' => true,
        ])->assertCreated()->json('data');

        $this->assertSame('精装帆布袋', $gift['name_zh']);

        Offer::create([
            'name' => 'Free Tote Gift',
            'type' => Offer::TYPE_GIFT,
            'applies_to' => Offer::APPLIES_TO_ALL,
            'min_quantity' => 1,
            'percent_off' => '0.00',
            'gift_id' => $gift['id'],
            'gift_quantity' => 1,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->create(['email_verified_at' => now(), 'locale' => 'zh-CN']);
        Sanctum::actingAs($customer, ['customer']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($customer, ['customer']);

        $this->postJson('/api/v1/cart/items', [
            'book_variant_id' => $variant->id,
            'quantity' => 1,
        ])->assertStatus(201);

        $this->getJson('/api/v1/cart')
            ->assertOk()
            ->assertJsonPath('data.free_gift.name_zh', '精装帆布袋');
    }
}
