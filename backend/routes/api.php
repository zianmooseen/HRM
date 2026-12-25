<?php

use App\Http\Controllers\Api\AttendanceCorrectionRequestController;
use App\Http\Controllers\Api\AttendanceRecordController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Api\Auth\CurrentUserController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CompanyBillingController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\ComplianceController;
use App\Http\Controllers\Api\ComplianceReportController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\EmployeeAccountController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EmployeeGovernmentProfileController;
use App\Http\Controllers\Api\EmployeeLeaveBalanceController;
use App\Http\Controllers\Api\EmployeeOnboardingController;
use App\Http\Controllers\Api\EmployeePayController;
use App\Http\Controllers\Api\EmployeeSalaryComponentController;
use App\Http\Controllers\Api\EmployeeServicePeriodController;
use App\Http\Controllers\Api\EmployeeTerminationController;
use App\Http\Controllers\Api\JobTitleController;
use App\Http\Controllers\Api\LeaveCalendarController;
use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\LeaveTypeController;
use App\Http\Controllers\Api\MohreEstablishmentController;
use App\Http\Controllers\Api\OnboardingTemplateController;
use App\Http\Controllers\Api\OrganizationScopeController;
use App\Http\Controllers\Api\PayrollPeriodController;
use App\Http\Controllers\Api\PlatformBillingController;
use App\Http\Controllers\Api\PlatformClientController;
use App\Http\Controllers\Api\PublicHolidayController;
use App\Http\Controllers\Api\SalaryComponentController;
use App\Http\Controllers\Api\SelfServiceController;
use App\Http\Controllers\Api\TemporaryWorkerController;
use App\Http\Controllers\Api\WpsComplianceController;
use App\Http\Controllers\Api\WpsPayrollBatchController;
use App\Http\Controllers\Api\WpsProviderController;
use App\Http\Controllers\Api\WpsSettingController;
use App\Http\Controllers\Api\WpsTransferProofController;
use App\Http\Middleware\ApplyOrganizationScope;
use App\Http\Middleware\ApplyPlatformCompanyScope;
use App\Http\Middleware\EnterClientForSupport;
use App\Http\Middleware\RequirePlatformAdmin;
use Illuminate\Support\Facades\Route;

// Feature flow step 1: API login must always return JSON, never Laravel's guest redirect to /home.
Route::post('/login', [AuthenticatedSessionController::class, 'store']);

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/me', CurrentUserController::class);
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy']);
    Route::get('/organization-scope', OrganizationScopeController::class);
});

Route::middleware(['auth:sanctum', RequirePlatformAdmin::class, ApplyPlatformCompanyScope::class])->group(function (): void {
    Route::get('/platform/clients', [PlatformClientController::class, 'index']);
    Route::post('/platform/clients', [PlatformClientController::class, 'store']);
    Route::post('/platform/clients/{client}/retry', [PlatformClientController::class, 'retry']);
    Route::get('/platform/billing/plans', [PlatformBillingController::class, 'plans']);
    Route::post('/platform/billing/plans', [PlatformBillingController::class, 'storePlan']);
    Route::get('/platform/billing/subscriptions', [PlatformBillingController::class, 'subscriptions']);
    Route::post('/platform/billing/companies/{company}/subscription', [PlatformBillingController::class, 'assignSubscription']);
    Route::get('/platform/billing/invoices', [PlatformBillingController::class, 'invoices']);
    Route::post('/platform/billing/companies/{company}/invoices', [PlatformBillingController::class, 'storeInvoice']);
    Route::post('/platform/billing/invoices/{invoice}/mark-paid', [PlatformBillingController::class, 'markInvoicePaid']);
    Route::get('/platform/wps-providers', [WpsProviderController::class, 'index']);
    Route::post('/platform/wps-providers', [WpsProviderController::class, 'store']);
    Route::put('/platform/wps-providers/{provider}', [WpsProviderController::class, 'update']);
    Route::get('/platform/wps-risk', [WpsComplianceController::class, 'risk']);
});

// Global platform events use central storage, independently of saved HR company selection.
Route::middleware(['auth:sanctum', RequirePlatformAdmin::class])->group(function (): void {
    Route::get('/platform/audit-logs', [AuditLogController::class, 'platformIndex']);
    Route::get('/platform/audit-logs/{id}', [AuditLogController::class, 'platformShow'])->whereNumber('id');
});

Route::middleware(['auth:sanctum', EnterClientForSupport::class, ApplyOrganizationScope::class])->group(function (): void {
    Route::get('/self/dashboard', [SelfServiceController::class, 'dashboard']);
    Route::get('/self/profile', [SelfServiceController::class, 'profile']);
    Route::get('/self/company', [SelfServiceController::class, 'company']);
    Route::get('/self/directory', [SelfServiceController::class, 'directory']);
    Route::get('/self/pay', [EmployeePayController::class, 'overview']);
    Route::get('/self/pay/history', [EmployeePayController::class, 'history']);
    Route::get('/dashboard', DashboardController::class);
    Route::get('/temporary-workers', [TemporaryWorkerController::class, 'index']);
    Route::post('/temporary-workers', [TemporaryWorkerController::class, 'store']);
    Route::get('/temporary-workers/{id}', [TemporaryWorkerController::class, 'show'])->whereNumber('id');
    Route::put('/temporary-workers/{id}', [TemporaryWorkerController::class, 'update'])->whereNumber('id');
    Route::post('/temporary-workers/{id}/entries', [TemporaryWorkerController::class, 'record'])->whereNumber('id');
    Route::post('/temporary-workers/{id}/entries/{entry}/void', [TemporaryWorkerController::class, 'void'])->whereNumber(['id', 'entry']);
    Route::get('/audit-logs', [AuditLogController::class, 'index']);
    Route::get('/audit-logs/{auditLog}', [AuditLogController::class, 'show']);

    Route::get('/companies', [CompanyController::class, 'index']);
    Route::get('/company', [CompanyController::class, 'current']);
    Route::put('/company', [CompanyController::class, 'update']);
    Route::get('/billing/current', [CompanyBillingController::class, 'current']);
    Route::get('/billing/invoices/{invoice}/download', [CompanyBillingController::class, 'downloadInvoice'])->whereNumber('invoice');

    Route::apiResource('branches', BranchController::class)->except(['show']);
    Route::apiResource('departments', DepartmentController::class)->except(['show']);
    Route::apiResource('job-titles', JobTitleController::class)->except(['show']);
    Route::get('/employees/lookup', [EmployeeController::class, 'lookup']);
    Route::apiResource('employees', EmployeeController::class);
    Route::post('/employees/{employee}/account', [EmployeeAccountController::class, 'store']);
    Route::get('/employees/{employee}/government-profile', [EmployeeGovernmentProfileController::class, 'show']);
    Route::put('/employees/{employee}/government-profile', [EmployeeGovernmentProfileController::class, 'update']);
    Route::get('/employees/{employee}/service-periods', [EmployeeServicePeriodController::class, 'index']);
    Route::post('/employees/{employee}/service-periods/extend', [EmployeeServicePeriodController::class, 'extend']);
    Route::post('/employees/{employee}/service-periods/rehire', [EmployeeServicePeriodController::class, 'rehire']);
    Route::get('/employee-terminations', [EmployeeTerminationController::class, 'index']);
    Route::post('/employees/{employee}/termination', [EmployeeTerminationController::class, 'store']);
    Route::post('/employee-terminations/{termination}/mark-paid', [EmployeeTerminationController::class, 'markPaid']);
    Route::get('/onboarding-templates', [OnboardingTemplateController::class, 'index']);
    Route::post('/onboarding-templates', [OnboardingTemplateController::class, 'store']);
    Route::get('/onboarding-cases', [EmployeeOnboardingController::class, 'index']);
    Route::post('/employees/{employee}/onboarding/start', [EmployeeOnboardingController::class, 'start']);
    Route::post('/onboarding-tasks/{task}', [EmployeeOnboardingController::class, 'updateTask']);
    Route::post('/onboarding-cases/{case}/complete', [EmployeeOnboardingController::class, 'complete']);
    Route::get('/documents', [DocumentController::class, 'index']);
    Route::post('/documents', [DocumentController::class, 'store']);
    Route::get('/documents/{document}/preview', [DocumentController::class, 'preview']);
    Route::get('/documents/{document}/download', [DocumentController::class, 'download']);
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy']);
    Route::get('/attendance-correction-requests', [AttendanceCorrectionRequestController::class, 'index']);
    Route::post('/attendance-correction-requests', [AttendanceCorrectionRequestController::class, 'store']);
    Route::post('/attendance-correction-requests/{correction}/approve', [AttendanceCorrectionRequestController::class, 'approve']);
    Route::post('/attendance-correction-requests/{correction}/reject', [AttendanceCorrectionRequestController::class, 'reject']);
    Route::apiResource('attendance-records', AttendanceRecordController::class);
    Route::get('/leave-types', [LeaveTypeController::class, 'index']);
    Route::get('/leave-calendar', LeaveCalendarController::class);
    Route::get('/leave-balances', [EmployeeLeaveBalanceController::class, 'index']);
    Route::post('/leave-balances/accrue-annual', [EmployeeLeaveBalanceController::class, 'accrueAnnual']);
    Route::post('/leave-balances', [EmployeeLeaveBalanceController::class, 'store']);
    Route::get('/leave-requests/day-count', [LeaveRequestController::class, 'dayCount']);
    Route::apiResource('leave-requests', LeaveRequestController::class)
        ->only(['index', 'store', 'show'])
        ->parameters(['leave-requests' => 'leaveRequest']);
    Route::get('/leave-requests/{leaveRequest}/sick-pay', [LeaveRequestController::class, 'sickPay']);
    Route::post('/leave-requests/{leaveRequest}/approve', [LeaveRequestController::class, 'approve']);
    Route::post('/leave-requests/{leaveRequest}/reject', [LeaveRequestController::class, 'reject']);
    Route::apiResource('salary-components', SalaryComponentController::class)->only(['index', 'store', 'update']);
    Route::apiResource('employee-salary-components', EmployeeSalaryComponentController::class)->only(['index', 'store', 'update']);
    Route::apiResource('payroll-periods', PayrollPeriodController::class)->only(['index', 'store', 'show']);
    Route::post('/payroll-periods/{payrollPeriod}/run', [PayrollPeriodController::class, 'run']);
    Route::post('/payroll-periods/{payrollPeriod}/approve', [PayrollPeriodController::class, 'approve']);
    Route::get('/wps-payroll-batches', [WpsPayrollBatchController::class, 'index']);
    Route::get('/wps-payroll-batches/{batch}', [WpsPayrollBatchController::class, 'show']);
    Route::get('/wps-payroll-batches/{batch}/download', [WpsPayrollBatchController::class, 'download']);
    Route::post('/wps-payroll-batches/{batch}/status', [WpsPayrollBatchController::class, 'updateStatus']);
    Route::post('/wps-payroll-batches/{batch}/proofs', [WpsTransferProofController::class, 'store']);
    Route::post('/wps-transfer-proofs/{proof}/verify', [WpsTransferProofController::class, 'verify']);
    Route::get('/wps-transfer-proofs/{proof}/download', [WpsTransferProofController::class, 'download']);
    Route::post('/payroll-periods/{payrollPeriod}/wps-export', [WpsPayrollBatchController::class, 'generate']);
    Route::apiResource('mohre-establishments', MohreEstablishmentController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('/wps-settings', [WpsSettingController::class, 'index']);
    Route::post('/wps-settings', [WpsSettingController::class, 'store']);
    Route::get('/wps-compliance', [WpsComplianceController::class, 'summary']);
    Route::get('/compliance/legal-rules', [ComplianceController::class, 'legalRules']);
    Route::get('/compliance/settings', [ComplianceController::class, 'settings']);
    Route::put('/compliance/settings', [ComplianceController::class, 'updateSettings']);
    Route::post('/compliance/gratuity', [ComplianceController::class, 'gratuity']);
    Route::get('/compliance/emiratisation', [ComplianceController::class, 'emiratisation']);
    Route::post('/compliance/emiratisation/snapshot', [ComplianceController::class, 'storeEmiratisationSnapshot']);
    Route::get('/compliance/reports', [ComplianceReportController::class, 'summary']);
    Route::get('/compliance/reports/export', [ComplianceReportController::class, 'export']);
    Route::post('/public-holidays/import', [PublicHolidayController::class, 'import']);
    Route::apiResource('public-holidays', PublicHolidayController::class)->except(['show']);
});
