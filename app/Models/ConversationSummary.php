<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConversationSummary extends Model
{
    protected $fillable = [
        'user_id',
        'summary',
        'up_to_message_id',
        'messages_summarized',
        'summarized_at',
    ];

    protected $casts = [
        'up_to_message_id' => 'integer',
        'messages_summarized' => 'integer',
        'summarized_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
