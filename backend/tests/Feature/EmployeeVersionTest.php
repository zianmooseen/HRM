<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Schema;
use Tests\Support\StoryTestCase;

class EmployeeVersionTest extends StoryTestCase
{
    public function test_stale_admin_cannot_overwrite_salary_relationships_or_audit(): void
    {
        $payload = $this->employeePayload(['employee_code' => 'FIXTURE', 'version' => 1, 'basic_salary' => 10000, 'phone' => 'Admin A']);
        $this->putJson('/api/employees/'.$this->employee->id, $payload)->assertOk();
        $this->signIn('company_admin');
        $this->putJson('/api/employees/'.$this->employee->id, [...$payload, 'phone' => 'Admin B', 'basic_salary' => 9000, 'branch_id' => null])->assertConflict();
        $employee = $this->employee->fresh();
        $this->assertSame('Admin A', $employee->phone);
        $this->assertSame('10000.00', $employee->basic_salary);
        $this->assertSame($this->branch->id, $employee->branch_id);
        $this->assertSame(1, AuditLog::where('action', 'employee.updated')->count());
        $version = $this->getJson('/api/employees/'.$employee->id)->assertOk()->json('data.employee.version');
        $this->putJson('/api/employees/'.$employee->id, [...$payload, 'version' => $version, 'phone' => 'Reloaded'])->assertOk()->assertJsonPath('data.employee.version', 3);
    }

    public function test_missing_or_invalid_version_is_rejected_without_changes(): void
    {
        foreach ([[], ['version' => null], ['version' => 0], ['version' => 'invalid']] as $extra) {
            $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['employee_code' => 'FIXTURE', ...$extra]))->assertUnprocessable();
        }
        $this->assertNull($this->employee->fresh()->phone);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'employee.updated']);
    }

    public function test_model_updates_advance_version_even_with_frozen_timestamps(): void
    {
        $this->getJson('/api/employees/'.$this->employee->id)->assertOk()->assertJsonPath('data.employee.version', 1);
        $this->employee->update(['status' => 'onboarding']);
        $this->assertSame(2, $this->employee->fresh()->version);
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['employee_code' => 'FIXTURE', 'version' => 1]))->assertConflict();
    }

    public function test_existing_employee_survives_tenant_version_migration(): void
    {
        Schema::table('employees', fn ($table) => $table->dropColumn('version'));
        $migration = require database_path('migrations/client/2026_12_13_000001_add_employee_version.php');
        $migration->up();
        $this->assertSame(1, $this->employee->fresh()->version);
        $this->assertSame('9000.00', $this->employee->fresh()->basic_salary);
        $this->putJson('/api/employees/'.$this->employee->id, $this->employeePayload(['employee_code' => 'FIXTURE', 'version' => 1]))->assertOk()->assertJsonPath('data.employee.version', 2);
    }

    public function test_no_op_api_save_also_advances_revision_and_rejects_a_repeat(): void
    {
        $payload = $this->employeePayload(['employee_code' => 'FIXTURE', 'version' => 1]);
        $this->putJson('/api/employees/'.$this->employee->id, $payload)->assertOk()->assertJsonPath('data.employee.version', 2);
        $this->putJson('/api/employees/'.$this->employee->id, [...$payload, 'version' => 2])->assertOk()->assertJsonPath('data.employee.version', 3);
        $this->putJson('/api/employees/'.$this->employee->id, [...$payload, 'version' => 2])->assertConflict();
        $this->assertSame(2, AuditLog::where('action', 'employee.updated')->count());
    }
}
