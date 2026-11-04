<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HelpMessageReply extends Model
{
    protected $fillable = ['help_message_id', 'sender', 'body'];
}
