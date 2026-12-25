<?php

namespace App\Http\Requests\Employee;

use App\Http\Requests\Concerns\AuthorizesEmployeeCompensation;
use App\Rules\UaeIban;
use Illuminate\Foundation\Http\FormRequest;

class StoreEmployeeRequest extends FormRequest
{
    use AuthorizesEmployeeCompensation;

    public function rules(): array
    {
        return [
            'salary' => ['missing'],
            'compensation' => ['missing'],
            'salary_components' => ['missing'],
            'employee_salary_components' => ['missing'],
            'branch_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'job_title_id' => ['nullable', 'integer'],
            'manager_employee_id' => ['nullable', 'integer'],
            'employee_code' => ['required', 'string', 'max:50'],
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'personal_email' => ['nullable', 'email', 'max:255'],
            'work_email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'gender' => ['nullable', 'string', 'max:50'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'is_uae_citizen' => ['boolean'],
            'skill_level' => ['nullable', 'string', 'max:100'],
            'is_skilled_worker' => ['boolean'],
            'work_permit_type' => ['nullable', 'string', 'max:100'],
            'work_permit_number' => ['nullable', 'string', 'max:100'],
            'labor_card_number' => ['nullable', 'string', 'max:100'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'hire_date' => ['nullable', 'date'],
            'probation_end_date' => ['nullable', 'date'],
            'contract_start_date' => ['nullable', 'date'],
            'contract_end_date' => ['nullable', 'date', 'after_or_equal:contract_start_date'],
            'employment_type' => ['nullable', 'string', 'max:100'],
            'contract_type' => ['nullable', 'string', 'max:100'],
            'status' => ['required', 'in:draft,onboarding,active,on_leave,suspended,terminated,archived'],
            'basic_salary' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999.99'],
            'monthly_salary' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999.99'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_iban' => ['nullable', 'string', 'max:34', new UaeIban],
            'bank_routing_code' => ['nullable', 'string', 'max:50'],
            'wps_person_id' => ['nullable', 'string', 'max:100'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('bank_iban')) {
            $this->merge(['bank_iban' => UaeIban::normalize($this->input('bank_iban'))]);
        }
    }
}
