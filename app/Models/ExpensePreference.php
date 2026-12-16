<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpensePreference extends Model
{
    protected $fillable = ['user_id', 'workspace_slug', 'trip_name'];
}
