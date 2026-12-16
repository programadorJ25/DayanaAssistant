<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MemoryEvent extends Model
{
    protected $fillable = [
        'memory_id',
        'user_id',
        'action',
        'previous_content',
        'new_content',
        'reason',
        'source_update_id',
    ];

    public function memory()
    {
        return $this->belongsTo(Memory::class);
    }
}
