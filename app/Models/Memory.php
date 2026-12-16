<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Memory extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_FORGOTTEN = 'forgotten';

    protected $fillable = [
        'user_id',
        'workspace_id',
        'workspace_scope',
        'project_id',
        'category',
        'subject',
        'content',
        'search_text',
        'content_hash',
        'status',
        'source',
        'source_update_id',
        'source_excerpt',
        'last_source_update_id',
        'version',
        'forgotten_at',
    ];

    protected $casts = [
        'workspace_scope' => 'integer',
        'version' => 'integer',
        'forgotten_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function workspace()
    {
        return $this->belongsTo(Workspace::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function events()
    {
        return $this->hasMany(MemoryEvent::class);
    }
}
