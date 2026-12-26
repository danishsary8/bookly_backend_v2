<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('coupon_id');
        });

        $coupon = DB::table('coupons')->where('code', 'NEWYEAR27')->whereNull('customer_id')
            ->where('type', 'percentage')->where('value', 10)->first();
        $legacy = DB::table('promotions')->where('title_en', 'New Year 2027');
        if ($coupon) {
            $legacy->update(['coupon_id' => $coupon->id, 'offer_id' => null]);
        } else {
            $legacy->update(['is_active' => false]);
        }

        DB::statement('ALTER TABLE promotions ADD CONSTRAINT promotions_discount_link_check CHECK (coupon_id IS NULL OR offer_id IS NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE promotions DROP CONSTRAINT promotions_discount_link_check');
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
        });
    }
};
