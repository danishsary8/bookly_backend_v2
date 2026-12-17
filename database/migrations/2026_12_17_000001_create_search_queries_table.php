<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What shoppers search for (2026-12-17): one row per normalized search text, no shopper, IP or email stored.
 * Feeds "trending searches" in the header search box and the staff search insights (top searches, searches with no results).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_queries', function (Blueprint $table) {
            $table->id();
            $table->string('term', 100)->unique();
            $table->unsignedInteger('searches')->default(0);
            $table->unsignedInteger('last_results')->default(0);
            $table->timestamp('last_searched_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_queries');
    }
};
