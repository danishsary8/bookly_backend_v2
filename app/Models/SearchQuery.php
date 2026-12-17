<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One normalized search text and how often shoppers searched it (no shopper data). */
class SearchQuery extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'searches' => 'integer',
            'last_results' => 'integer',
            'last_searched_at' => 'datetime',
        ];
    }
}
