<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Manual dashboard finance entry: income, expense, off-platform ad spend or stock purchase.
 */
class BusinessFinanceEntry extends Model
{
    use SoftDeletes;

    public const TYPE_INCOME = 'income';

    public const TYPE_EXPENSE = 'expense';

    public const TYPE_AD_SPEND = 'ad_spend';

    public const TYPE_PURCHASE = 'purchase';

    public const TYPES = [
        self::TYPE_INCOME,
        self::TYPE_EXPENSE,
        self::TYPE_AD_SPEND,
        self::TYPE_PURCHASE,
    ];

    protected $fillable = [
        'customer_id',
        'category_key',
        'entry_type',
        'group',
        'label',
        'amount',
        'currency',
        'occurred_on',
        'listing_type',
        'listing_id',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'occurred_on' => 'date:Y-m-d',
    ];
}
