<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HelpMessage extends Model
{
    protected $fillable = ['customer_id', 'type', 'subject', 'message', 'status', 'admin_reply', 'replied_at', 'category', 'priority'];

    protected $casts = ['replied_at' => 'datetime'];

    public function replies()
    {
        return $this->hasMany(HelpMessageReply::class)->orderBy('id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id', 'customer_id');
    }
}
