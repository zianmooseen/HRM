<?php

namespace App\Http\Resources;

use App\Services\Auth\CompanyAccess;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $companyId = app(CompanyAccess::class)->currentCompany($this->resource)?->id;

        return [
            'compensation_scopes' => $this->whenLoaded('roles', fn () => $this->roles
                ->filter(fn ($role) => $role->permissions->contains('slug', 'payroll.run')
                    && (($role->slug === 'super_admin' && $role->pivot->scope === 'global')
                        || (int) $role->pivot->company_id === (int) $companyId))
                ->map(fn ($role) => [
                    'company_id' => $role->pivot->company_id,
                    'branch_id' => $role->pivot->branch_id,
                    'department_id' => $role->pivot->department_id,
                    'scope' => $role->pivot->scope,
                ])->values(), []),
            'id' => $this->id,
            'client_id' => app(TenantDatabaseManager::class)->current()?->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('slug')->values(), []),
            'permissions' => $this->whenLoaded('roles', fn () => $this->roles
                ->flatMap(fn ($role) => $role->permissions->pluck('slug'))
                ->unique()
                ->values(), []),
            'companies' => $this->whenLoaded('scopedCompanies', fn () => $this->scopedCompanies
                ->map(fn ($company) => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'timezone' => $company->timezone,
                    'scope' => $company->pivot->scope,
                ])
                ->values(), []),
        ];
    }
}
