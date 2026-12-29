<?php

use App\Support\StarterCategories;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('name_km', 100)->nullable();
            $table->string('name_zh', 100)->nullable();
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->string('title_zh', 120)->nullable();
            $table->string('description_zh', 300)->nullable();
        });

        Schema::table('promotions', function (Blueprint $table) {
            $table->string('title_zh', 120)->nullable();
            $table->string('body_zh', 500)->nullable();
            $table->string('cta_label_zh', 40)->nullable();
        });

        Schema::table('gifts', function (Blueprint $table) {
            $table->string('name_zh', 100)->nullable();
        });

        StarterCategories::backfillTranslations();
    }

    public function down(): void
    {
        Schema::table('gifts', function (Blueprint $table) {
            $table->dropColumn('name_zh');
        });

        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn(['title_zh', 'body_zh', 'cta_label_zh']);
        });

        Schema::table('collections', function (Blueprint $table) {
            $table->dropColumn(['title_zh', 'description_zh']);
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['name_km', 'name_zh']);
        });
    }
};
