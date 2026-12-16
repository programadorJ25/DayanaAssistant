<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleConnection extends Model
{
    protected $fillable = [
        'user_id',
        'google_email',
        'access_token',
        'refresh_token',
        'expires_at',
        'scope',
        'status',
        'connected_at',
    ];

    // Los tokens nunca salen en toArray()/JSON ni en logs.
    protected $hidden = ['access_token', 'refresh_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'expires_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
