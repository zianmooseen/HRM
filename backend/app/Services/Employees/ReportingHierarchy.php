<?php

namespace App\Services\Employees;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Scopes\OrganizationScope;
use Illuminate\Validation\ValidationException;

class ReportingHierarchy
{
    public function validateForSave(Employee $employee): void
    {
        // 1. Lock company graph writers inside the model save transaction, before employee writes.
        $connection = $employee->getConnection();
        $companyIds = array_unique(array_filter([$employee->company_id, $employee->getRawOriginal('company_id')]));
        sort($companyIds, SORT_NUMERIC);
        $companies = Company::on($connection->getName())->withoutGlobalScope(OrganizationScope::class)
            ->whereIn('id', $companyIds)->orderBy('id')
            // Allow ordinary FK key-share locks; serialize only graph writers.
            ->lock($connection->getDriverName() === 'pgsql' ? 'for no key update' : true)->get();
        if ($companies->count() !== count($companyIds)) {
            $this->invalid('The reporting company is invalid.');
        }
        if ($employee->exists && $employee->isDirty('company_id') && Employee::on($connection->getName())
            ->withoutGlobalScope(OrganizationScope::class)->withTrashed()->where('manager_employee_id', $employee->id)->exists()) {
            $this->invalid('Clear the employee reporting links before changing their company.');
        }
        // 2. Traverse complete company ancestry; reject new cycles and existing corruption.
        $managerId = $employee->manager_employee_id;
        $visited = [];
        $first = true;
        while ($managerId !== null) {
            if ((int) $managerId === (int) $employee->getKey() && $employee->getKey() !== null) {
                $this->invalid('The selected manager would create a circular reporting relationship.');
            }
            if (isset($visited[$managerId])) {
                $this->invalid('The selected manager belongs to an existing circular reporting hierarchy.');
            }
            $visited[$managerId] = true;
            // Inspect complete ancestry in this company, including nodes outside the actor's visible branch.
            $manager = Employee::on($connection->getName())->withoutGlobalScope(OrganizationScope::class)->withTrashed()
                ->where('company_id', $employee->company_id)->find($managerId);
            if (! $manager || ($first && $manager->trashed())) {
                $this->invalid('The selected manager must be an available employee in the same company and client.');
            }
            $managerId = $manager->manager_employee_id;
            $first = false;
        }
    }

    public function cycles(int $companyId): array
    {
        $edges = Employee::withoutGlobalScope(OrganizationScope::class)->withTrashed()
            ->where('company_id', $companyId)->pluck('manager_employee_id', 'id')->all();
        $done = [];
        $cycles = [];
        foreach (array_keys($edges) as $start) {
            $path = [];
            $positions = [];
            $id = $start;
            while ($id !== null && array_key_exists($id, $edges) && ! isset($done[$id])) {
                if (isset($positions[$id])) {
                    $cycle = array_slice($path, $positions[$id]);
                    sort($cycle);
                    $cycles[] = $cycle;
                    break;
                }
                $positions[$id] = count($path);
                $path[] = $id;
                $id = $edges[$id];
            }
            foreach ($path as $visited) {
                $done[$visited] = true;
            }
        }

        return $cycles;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['manager_employee_id' => [$message]]);
    }
}
