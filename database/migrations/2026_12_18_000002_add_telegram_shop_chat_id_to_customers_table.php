<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Telegram chat that may shop with this account (Telegram shopping, 2026-12-18). Set only when the chat shared
 * the account's verified phone number in the shop, unlike telegram_chat_id, which the website's "order updates" link
 * also sets without that proof. One account per chat: connecting another account moves the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->bigInteger('telegram_shop_chat_id')->nullable()->unique()->after('telegram_chat_id');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['telegram_shop_chat_id']);
            $table->dropColumn('telegram_shop_chat_id');
        });
    }
};
