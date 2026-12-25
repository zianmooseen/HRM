<?php

namespace App\Http\Requests\Employee;

use App\Http\Requests\Concerns\AuthorizesEmployeeCompensation;
use Illuminate\Foundation\Http\FormRequest;

class RehireEmployeeRequest extends FormRequest
{
    use AuthorizesEmployeeCompensation;

    public function rules(): array
    {
        return [
            'salary' => ['missing'],
            'compensation' => ['missing'],
            'salary_components' => ['missing'],
            'employee_salary_components' => ['missing'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'employment_type' => ['nullable', 'string', 'max:100'],
            'contract_type' => ['nullable', 'string', 'max:100'],
            'basic_salary' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999.99'],
            'change_reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
