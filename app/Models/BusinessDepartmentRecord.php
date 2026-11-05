<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BusinessDepartmentRecord extends Model
{
    protected $fillable = ['business_id', 'department', 'area', 'title', 'details', 'status', 'due_date', 'created_by'];

    protected $casts = ['due_date' => 'date:Y-m-d'];
}
