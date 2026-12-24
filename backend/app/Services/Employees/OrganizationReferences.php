<?php

namespace App\Services\Employees;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\JobTitle;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class OrganizationReferences
{
    private const REFERENCES = ['branch_id' => Branch::class, 'department_id' => Department::class, 'job_title_id' => JobTitle::class];

    public function needsValidation(Model $model): bool
    {
        return $model->isDirty('company_id') || $model->isDirty(array_keys(self::REFERENCES));
    }

    public function validateForSave(Model $model): void
    {
        // 1. Serialize assignments with deletion before writing any dependent row.
        $this->lockCompanies($model);
        foreach (self::REFERENCES as $field => $class) {
            if ($model->getAttribute($field) === null || (! $model->isDirty($field) && ! $model->isDirty('company_id'))) {
                continue;
            }
            if (! $class::on($model->getConnection()->getName())->withoutGlobalScope(OrganizationScope::class)
                ->where('company_id', $model->company_id)->whereKey($model->getAttribute($field))->exists()) {
                throw ValidationException::withMessages([$field => ['Select an available record in the same company and client.']]);
            }
        }
    }

    public function delete(Model $model, callable $audit): void
    {
        $model->getConnection()->transaction(function () use ($model, $audit): void {
            // 1. Use the same company-before-dependent lock order as assignments/reporting changes.
            $this->lockCompanies($model);
            $current = $model->newQuery()->withoutGlobalScope(OrganizationScope::class)
                ->where('company_id', $model->company_id)->lockForUpdate()->findOrFail($model->getKey());
            $field = match ($model::class) {
                Branch::class => 'branch_id', Department::class => 'department_id', JobTitle::class => 'job_title_id',
            };
            $references = [['employees', $field]];
            if ($model instanceof Branch) {
                $references = [...$references, ['departments', $field], ['mohre_establishments', $field], ['temporary_workers', $field]];
            }
            if (! $model instanceof JobTitle) {
                $references = [...$references, ['user_roles', $field], ['leave_policies', 'applies_to_'.$field]];
            }
            // 2. Inspect all references, including historical/hidden rows, on this tenant only.
            foreach ($references as [$table, $column]) {
                abort_if($model->getConnection()->table($table)->where($column, $current->getKey())->exists(), 409,
                    'This record is still referenced. Reassign its dependencies before deleting it.');
            }
            // 3. Deletion and its audit either commit together or both roll back.
            $before = $current->toArray();
            $current->delete();
            $audit($current, $before);
        });
    }

    private function lockCompanies(Model $model): void
    {
        $ids = array_unique(array_filter([$model->company_id, $model->getRawOriginal('company_id')]));
        sort($ids, SORT_NUMERIC);
        $connection = $model->getConnection();
        $companies = Company::on($connection->getName())->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('id', $ids)->orderBy('id')
            ->lock($connection->getDriverName() === 'pgsql' ? 'for no key update' : true)->get();
        if (! $ids || $companies->count() !== count($ids)) {
            throw ValidationException::withMessages(['company_id' => ['Select an available company in this client.']]);
        }
    }
}
