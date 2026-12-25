<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StorageCleanupTask extends Model
{
    protected $fillable = [
        'company_id', 'disk', 'path', 'status', 'attempts', 'available_at', 'completed_at', 'last_error_type',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'available_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
