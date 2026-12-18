<?php

namespace Tests\Feature\Staff;

use App\Models\Customer;
use App\Models\SearchQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsStaff;
use Tests\TestCase;

class SearchInsightsTest extends TestCase
{
    use ActsAsStaff, RefreshDatabase;

    private function logged(string $term, int $searches, int $results, int $daysAgo = 0): void
    {
        SearchQuery::create(['term' => $term, 'searches' => $searches, 'last_results' => $results, 'last_searched_at' => now()->subDays($daysAgo)]);
    }

    public function test_staff_see_top_searches_and_searches_that_found_nothing(): void
    {
        $this->logged('harry potter', 12, 4);
        $this->logged('dune', 5, 1);
        $this->logged('khmer comics', 7, 0);
        $this->logged('old term', 50, 3, daysAgo: 40);

        $data = $this->withToken($this->staffToken(admin: true))
            ->getJson('/api/v1/staff/search-insights')
            ->assertOk()
            ->json('data');

        $this->assertSame(['harry potter', 'dune'], array_column($data['top'], 'term'));
        $this->assertSame(12, $data['top'][0]['searches']);
        $this->assertSame(4, $data['top'][0]['last_results']);
        $this->assertArrayHasKey('last_searched_at', $data['top'][0]);
        $this->assertSame(['khmer comics'], array_column($data['no_results'], 'term'));
        $this->assertSame(30, $data['days']);
    }

    public function test_days_is_clamped_between_1_and_90(): void
    {
        $this->logged('old term', 50, 3, daysAgo: 80);
        $token = $this->staffToken(admin: true);

        $wide = $this->withToken($token)->getJson('/api/v1/staff/search-insights?days=999')->assertOk()->json('data');
        $this->assertSame(90, $wide['days']);
        $this->assertSame(['old term'], array_column($wide['top'], 'term'));

        $narrow = $this->withToken($token)->getJson('/api/v1/staff/search-insights?days=0')->assertOk()->json('data');
        $this->assertSame(1, $narrow['days']);
        $this->assertSame([], $narrow['top']);
    }

    public function test_customers_cannot_read_search_insights(): void
    {
        $token = Customer::factory()->create()->createToken('t', ['customer'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/staff/search-insights')->assertForbidden();
    }
}
