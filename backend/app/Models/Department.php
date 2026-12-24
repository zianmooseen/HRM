<?php

namespace App\Models;

use App\Models\Concerns\ValidatesOrganizationReferences;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use SoftDeletes;
    use ValidatesOrganizationReferences;

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'code',
        'manager_employee_id',
        'status',
        'created_by',
        'updated_by',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
