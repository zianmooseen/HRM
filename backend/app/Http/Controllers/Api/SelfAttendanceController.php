<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Resources\AttendanceRecordResource;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\CompanyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class SelfAttendanceController extends Controller
{
    use RespondsWithApiEnvelope;

    private const SOURCE = 'self_service';

    public function __construct(private readonly CompanyAccess $access, private readonly AuditLogger $audit) {}

    public function show(Request $request): JsonResponse
    {
        [$company, $employee] = $this->scope($request);
        $now = CarbonImmutable::now($company->timezone);
        $record = $this->record($employee, $now)->first();

        return $this->success('Punch status retrieved.', $this->state($company, $employee, $now, $record));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:in,out']]);
        [$company, $employee] = $this->scope($request);

        return $employee->getConnection()->transaction(function () use ($request, $company, $employee, $data): JsonResponse {
            // Share-lock the setting before locking this employee and their attendance record.
            $company = Company::query()->whereKey($company->id)->sharedLock()->firstOrFail();
            $employee = Employee::query()->whereKey($employee->id)
                ->where('company_id', $company->id)->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now($company->timezone);
            abort_unless($this->enabled($company, $employee), 403, 'Punching is unavailable for this employee.');

            $query = $this->record($employee, $now);
            $record = (clone $query)->lockForUpdate()->first();
            $before = null;
            if ($data['action'] === 'in') {
                abort_if($record, 409, 'Attendance already exists for today.');
                $inserted = AttendanceRecord::query()->insertOrIgnore([
                    'company_id' => $company->id,
                    'employee_id' => $employee->id,
                    'date' => $now->toDateString(),
                    'check_in' => $now->toTimeString(),
                    'status' => 'present',
                    'source' => self::SOURCE,
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                abort_unless($inserted, 409, 'Attendance already exists for today.');
                $record = $query->firstOrFail();
            } else {
                abort_unless($this->canPunchOut($record), 409, 'There is no open self-service punch for today.');
                $before = $record->toArray();
                $record->update(['check_out' => $now->toTimeString(), 'updated_by' => $request->user()->id]);
            }

            $event = $data['action'] === 'in' ? 'attendance.punched_in' : 'attendance.punched_out';
            $this->audit->log($request, $event, $record, $before, $record->toArray());

            return $this->success('Attendance punch recorded.', $this->state($company, $employee, $now, $record));
        });
    }

    private function scope(Request $request): array
    {
        $user = $request->user()->loadMissing('roles.permissions', 'scopedCompanies');
        $company = $this->access->ensureCompany($user)->fresh();
        abort_unless($company, 404);
        $employee = $user->employeeRecord()->where('company_id', $company->id)->firstOrFail();
        abort_unless($this->access->canAccessEmployee($user, $employee, 'attendance.view'), 403);

        return [$company, $employee];
    }

    private function record(Employee $employee, CarbonImmutable $now): Builder
    {
        return AttendanceRecord::withTrashed()->where('company_id', $employee->company_id)
            ->where('employee_id', $employee->id)->where('date', $now->toDateString());
    }

    private function enabled(Company $company, Employee $employee): bool
    {
        return $company->self_service_punch_enabled && $company->status === 'active'
            && $employee->status === 'active';
    }

    private function canPunchOut(?AttendanceRecord $record): bool
    {
        return $record?->source === self::SOURCE && ! $record->trashed() && $record->check_in !== null && $record->check_out === null;
    }

    private function state(Company $company, Employee $employee, CarbonImmutable $now, ?AttendanceRecord $record): array
    {
        $enabled = $this->enabled($company, $employee);

        return [
            'enabled' => $enabled,
            'can_punch_in' => $enabled && ! $record,
            'can_punch_out' => $enabled && $this->canPunchOut($record),
            'date' => $now->toDateString(),
            'attendance_record' => $record && ! $record->trashed() ? new AttendanceRecordResource($record) : null,
        ];
    }
}
