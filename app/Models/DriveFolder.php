<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DriveFolder extends Model
{
    protected $fillable = [
        'user_id',
        'path_hash',
        'path',
        'folder_id',
        'parent_folder_id',
    ];
}
