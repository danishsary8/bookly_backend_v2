<?php

namespace Tests\Feature\Credit;

use App\Models\Customer;
use App\Services\Credit\CreditWallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsOrders;
use Tests\TestCase;

class FinancialReconciliationTest extends TestCase
{
    use BuildsOrders, RefreshDatabase;

    public function test_report_separates_currencies_and_flags_each_exception_without_writing(): void
    {
        $customer = Customer::factory()->create();
        $order = $this->deliveredOrder($customer, [[$this->physical(), 1]]);
        app(CreditWallet::class)->move($customer, 500, 'opening');
        $this->assertSame(0, Artisan::call('finance:reconcile'));
        $clean = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, array_sum($clean['exceptions']));
        $this->assertSame('10.00', $clean['receipts'][0]['amount']);

        $order->payments()->create(['provider' => 'bakong', 'currency' => 'KHR', 'amount' => '41000.00', 'status' => 'succeeded']);
        $order->update(['status' => 'cancelled', 'credit_used_cents' => 100]);
        DB::table('credit_wallets')->update(['balance_cents' => 499]);
        $this->assertSame(1, Artisan::call('finance:reconcile'));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(2, $report['receipts']);
        $this->assertSame(1, $report['exceptions']['wallet_mismatch']);
        $this->assertSame(1, $report['exceptions']['multiple_receipts']);
        $this->assertSame(1, $report['exceptions']['paid_cancellation']);
        $this->assertSame(1, $report['exceptions']['missing_restoration']);
        $this->assertSame(499, app(CreditWallet::class)->balance($customer));
    }
}
