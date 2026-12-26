<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $parent = DB::table('categories')->where('slug', 'comics-manga')->whereNull('deleted_at')->first();
        if ($parent === null) {
            return;
        }

        $now = now();
        $comics = DB::table('categories')->where('slug', 'comics')->first();
        $comicsId = $comics?->id ?? DB::table('categories')->insertGetId([
            'slug' => 'comics', 'name' => 'Comics', 'parent_id' => $parent->id, 'sort_order' => 20,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($comics?->deleted_at !== null) {
            DB::table('categories')->where('id', $comicsId)->update(['deleted_at' => null, 'updated_at' => $now]);
        }

        $legacy = DB::table('categories')->where('parent_id', $parent->id)
            ->whereIn('slug', ['marvel', 'dc-comics', 'dc'])->whereNull('deleted_at')->pluck('id');
        if ($legacy->isEmpty()) {
            return;
        }

        $memberships = DB::table('book_categories')->whereIn('category_id', $legacy);
        DB::table('book_categories')->insertOrIgnoreUsing(['book_id', 'category_id'],
            (clone $memberships)->select('book_id')->selectRaw('? AS category_id', [$comicsId]));

        // Keep the eligibility of brand-specific offers without broadening them to all comics.
        DB::table('offer_targets')->insertOrIgnoreUsing(['offer_id', 'book_id', 'created_at', 'updated_at'],
            DB::table('offer_targets as target')->join('book_categories as membership', 'membership.category_id', '=', 'target.category_id')
                ->whereIn('target.category_id', $legacy)
                ->select('target.offer_id', 'membership.book_id')
                ->selectRaw('? AS created_at, ? AS updated_at', [$now, $now]));
        DB::table('offer_targets')->whereIn('category_id', $legacy)->delete();

        // Keep archived category IDs and original memberships for audit and recovery.
        DB::table('categories')->whereIn('id', $legacy)->update(['deleted_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        // One-way data migration. Reversing it here could undo catalogue and offer edits made after deployment.
        // Use a pre-migration backup to recover the original catalogue data.
    }
};
