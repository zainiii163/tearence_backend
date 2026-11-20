<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketplaceHold extends Model
{
    protected $table = 'marketplace_holds';

    protected $guarded = ['id'];

    protected $casts = [
        'seller_amount' => 'decimal:2',
        'release_at' => 'datetime',
        'received_at' => 'datetime',
        'released_at' => 'datetime',
        'disputed_at' => 'datetime',
    ];
}
