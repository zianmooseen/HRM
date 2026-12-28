<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmployeeInvitation extends Model
{
    protected $fillable = ['company_id', 'employee_id', 'invited_email', 'token_hash', 'expires_at', 'accepted_at', 'status', 'invited_by'];

    protected $hidden = ['token_hash'];

    protected $casts = ['expires_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime'];
}
