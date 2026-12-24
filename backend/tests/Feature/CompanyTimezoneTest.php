<?php

namespace Tests\Feature;

use App\Models\Company;
use Tests\Support\StoryTestCase;

class CompanyTimezoneTest extends StoryTestCase
{
    public function test_hr_and_employee_receive_only_their_authorized_company_timezone(): void
    {
        $other = Company::create(['name' => 'Other', 'timezone' => 'America/New_York']);
        foreach (['hr_manager', 'employee'] as $role) {
            $this->signIn($role);
            $response = $this->getJson('/api/me')->assertOk();
            $response->assertJsonPath('data.user.companies.0.timezone', 'Asia/Dubai');
            $this->assertNotContains($other->id, array_column($response->json('data.user.companies'), 'id'));
            $this->getJson('/api/company')->assertForbidden();
        }
    }

    public function test_organization_selector_exposes_each_authorized_company_timezone(): void
    {
        $this->getJson('/api/organization-scope')->assertOk()->assertJsonPath('data.companies.0.timezone', 'Asia/Dubai');
        $this->signIn('super_admin', 'global');
        $this->getJson('/api/organization-scope')->assertOk()->assertJsonPath('data.companies.0.timezone', 'Asia/Dubai');
    }

    public function test_invalid_timezone_is_rejected_and_valid_timezones_are_accepted(): void
    {
        $payload = ['name' => $this->company->name, 'country' => 'AE', 'default_currency' => 'AED', 'status' => 'active', 'emiratisation_category' => 'not_applicable'];
        $this->putJson('/api/company', [...$payload, 'timezone' => 'Not/A_Timezone'])->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->assertSame('Asia/Dubai', $this->company->fresh()->timezone);
        foreach (['UTC', 'America/New_York', 'Asia/Dubai'] as $timezone) {
            $this->putJson('/api/company', [...$payload, 'timezone' => $timezone])->assertOk()->assertJsonPath('data.company.timezone', $timezone);
        }
    }

    public function test_attendance_and_correction_dates_remain_date_only_in_a_non_utc_company(): void
    {
        $this->company->update(['timezone' => 'America/New_York']);
        $this->postJson('/api/attendance-records', ['employee_id' => $this->employee->id, 'date' => '2027-01-01',
            'check_in' => '09:00', 'check_out' => '18:00', 'status' => 'present', 'source' => 'manual'])
            ->assertCreated()->assertJsonPath('data.attendance_record.date', '2027-01-01');
        $this->postJson('/api/attendance-correction-requests', ['employee_id' => $this->employee->id, 'date' => '2027-01-02',
            'correction_type' => 'wrong_time', 'requested_status' => 'present', 'reason' => 'Date-only regression'])
            ->assertCreated()->assertJsonPath('data.attendance_correction_request.date', '2027-01-02');
        $this->postJson('/api/attendance-records', ['employee_id' => $this->employee->id, 'date' => '2027-02-30',
            'status' => 'present', 'source' => 'manual'])->assertUnprocessable()->assertJsonValidationErrors('date');
    }
}
