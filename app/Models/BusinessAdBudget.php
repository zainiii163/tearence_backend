<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Monthly advertising budget a business sets for its dashboard category.
 */
class BusinessAdBudget extends Model
{
    protected $fillable = [
        'customer_id',
        'category_key',
        'monthly_amount',
        'currency',
    ];

    protected $casts = [
        'monthly_amount' => 'decimal:2',
    ];
}
