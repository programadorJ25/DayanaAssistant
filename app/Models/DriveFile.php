<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DriveFile extends Model
{
    public const PENDING = 'pending';
    public const UPLOADING = 'uploading';
    public const UPLOADED = 'uploaded';
    public const FAILED = 'failed';

    protected $fillable = [
        'user_id',
        'idempotency_key',
        'workspace_id',
        'project_id',
        'category',
        'original_name',
        'drive_name',
        'mime_type',
        'size_bytes',
        'sha256',
        'temp_path',
        'status',
        'attempts',
        'last_error',
        'drive_file_id',
        'drive_folder_id',
        'drive_path',
        'web_view_link',
        'uploaded_at',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'attempts' => 'integer',
        'drive_path' => 'array',
        'uploaded_at' => 'datetime',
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
}
