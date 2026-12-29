<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Services\Orders\DeliveryArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChineseLocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_accept_language_zh_cn_sets_chinese_locale_on_customer_routes(): void
    {
        $customer = Customer::factory()->create(['locale' => 'en']);
        Sanctum::actingAs($customer, ['customer']);

        $response = $this->withHeader('Accept-Language', 'zh-CN')
            ->patchJson('/api/v1/me', [
                'locale' => 'zh-CN',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.locale', 'zh-CN');

        $customer->refresh();
        $this->assertSame('zh-CN', $customer->locale);
        $this->assertSame('zh-CN', $customer->preferredLocale());
    }

    public function test_chinese_api_messages_and_emails_translate_with_zh_cn_locale(): void
    {
        App::setLocale('zh-CN');

        $this->assertSame('你的购物车还是空的。', __('messages.checkout_cart_empty'));
        $this->assertSame('订单已确认：BK-100', __('mail.order_placed_subject', ['number' => 'BK-100']));
        $this->assertSame('你好！我是 Bookly 自动助手，有什么可以帮你的？', __('assistant.greeting'));
        $this->assertSame('已用店铺余额抵扣：5.00 美元。', __('credit.wallet_paid', ['amount' => '5.00']));
        $this->assertSame('此对话已结束。', __('support.closed'));
    }

    public function test_zh_cn_lang_files_cover_all_english_keys(): void
    {
        foreach (['assistant', 'credit', 'mail', 'messages', 'support', 'telegram_shop', 'validation'] as $file) {
            $en = require base_path("lang/en/{$file}.php");
            $zh = require base_path("lang/zh-CN/{$file}.php");
            $missing = array_diff(array_keys($en), array_keys($zh));
            $this->assertSame([], $missing, "lang/zh-CN/{$file}.php is missing keys");
        }
    }

    public function test_chinese_province_names_resolve_correct_shipping_area_and_estimates(): void
    {
        $this->assertSame('phnom_penh', DeliveryArea::forPlace('金边', null));
        $this->assertSame('phnom_penh', DeliveryArea::detectProvince('金边', null)['code'] ?? null);
        $this->assertSame('kandal', DeliveryArea::detectProvince('干拉省', null)['code'] ?? null);
        $this->assertSame('siem_reap', DeliveryArea::detectProvince('暹粒', null)['code'] ?? null);
        $this->assertSame('preah_sihanouk', DeliveryArea::detectProvince('西港', null)['code'] ?? null);
        $this->assertSame('mondulkiri', DeliveryArea::detectProvince(null, '蒙多基里省')['code'] ?? null);
        $this->assertSame('ratanakiri', DeliveryArea::detectProvince('拉达那基里', null)['code'] ?? null);

        $response = $this->getJson('/api/v1/delivery/options')->assertOk();
        $response->assertJsonFragment([
            'code' => 'phnom_penh',
            'name_en' => 'Phnom Penh',
            'name_km' => 'ភ្នំពេញ',
            'name_zh' => '金边',
            'delivery_time_zh' => '当日或次日送达',
        ]);
    }
}
