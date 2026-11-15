<?php

namespace Tests\Feature;

use App\Models\EmployeeServicePeriod;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class IdentityBoundaryStoryTest extends StoryTestCase
{
    #[DataProvider('invalidCredentials')]
    public function test_missing_or_malformed_login_credentials_never_authenticate(array $payload, string $field): void
    {
        // Use a fresh guest guard: the shared story fixture starts authenticated.
        auth()->forgetGuards();
        $this->postJson('/api/login', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidCredentials(): array
    {
        return ['AUTH-004 no fields' => [[], 'password'], 'AUTH-004 blank login' => [['login' => '', 'password' => 'fixture'], 'login'],
            'AUTH-004 blank password' => [['login' => 'fixture', 'password' => ''], 'password'],
            'AUTH-004 array login' => [['login' => ['fixture'], 'password' => 'fixture'], 'login'],
            'AUTH-004 overlong login' => [['login' => str_repeat('a', 256), 'password' => 'fixture'], 'login'],
            'AUTH-004 array password' => [['login' => 'fixture', 'password' => ['fixture']], 'password'],
            'AUTH-007 forged organization' => [['login' => 'fixture', 'password' => 'fixture', 'organization_id' => 'not-a-valid-organization'], 'organization_id']];
    }

    public function test_second_account_creation_cannot_replace_employee_login_or_credentials(): void
    {
        $payload = ['username' => 'qa.identity', 'email' => 'identity@example.test', 'password' => 'Synthetic-Password-123!', 'password_confirmation' => 'Synthetic-Password-123!'];
        $path = '/api/employees/'.$this->employee->id.'/account';
        $id = $this->postJson($path, $payload)->assertCreated()->json('data.user.id');
        $hash = User::findOrFail($id)->password;
        $this->postJson($path, [...$payload, 'username' => 'replacement', 'email' => 'replacement@example.test'])->assertUnprocessable();
        $this->assertSame($id, $this->employee->fresh()->user_id);
        $this->assertSame($hash, User::findOrFail($id)->password);
        $this->assertTrue(Hash::check($payload['password'], $hash));
        $this->assertDatabaseMissing('users', ['username' => 'replacement']);
    }

    public function test_contract_extension_backwards_is_rejected_and_rehire_cannot_duplicate_active_service(): void
    {
        EmployeeServicePeriod::create(['company_id' => $this->company->id, 'employee_id' => $this->employee->id,
            'start_date' => '2024-01-01', 'end_date' => '2026-12-31', 'status' => 'active']);
        $this->postJson('/api/employees/'.$this->employee->id.'/service-periods/extend', ['end_date' => '2026-01-01', 'change_reason' => 'Invalid backwards extension'])->assertUnprocessable();
        $this->postJson('/api/employees/'.$this->employee->id.'/service-periods/rehire', ['start_date' => '2027-01-01'])->assertUnprocessable();
        $this->assertDatabaseCount('employee_service_periods', 1);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
