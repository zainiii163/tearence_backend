<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One member following another (users.user_id on both sides). */
class UserFollow extends Model
{
    protected $table = 'user_follows';

    protected $fillable = ['follower_id', 'followed_id'];
}
