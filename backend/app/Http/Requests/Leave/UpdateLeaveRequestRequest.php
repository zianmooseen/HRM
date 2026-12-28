<?php

namespace App\Http\Requests\Leave;

class UpdateLeaveRequestRequest extends StoreLeaveRequestRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'employee_id' => ['prohibited'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }
}
