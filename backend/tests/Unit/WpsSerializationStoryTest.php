<?php

namespace Tests\Unit;

use App\Models\Company;
use App\Models\PayrollPeriod;
use App\Services\Payroll\GenericSifExporter;
use Tests\TestCase;

class WpsSerializationStoryTest extends TestCase
{
    public function test_untrusted_separators_cannot_inject_wps_records_or_change_control_totals(): void
    {
        $company = new Company(['mohre_establishment_number' => "COMPANY,\nSCR,FAKE", 'wps_agent_code' => 'AGENT', 'wps_file_sender_id' => 'SENDER']);
        $period = new PayrollPeriod(['period_start' => '2026-11-01']);
        $period->setRelation('company', $company);
        $file = (new GenericSifExporter)->generate($period, collect([['wps_person_id' => "PERSON,\r\nEDR,FAKE", 'bank_routing_code' => 'ROUTE',
            'bank_iban' => 'AE070331234567890123456', 'salary_month' => '2026-11', 'fixed_income' => 9000,
            'variable_income' => 0, 'days_in_period' => 30, 'employee_code' => "CODE,\nSCR,FAKE", 'net_pay' => 9000]]));
        $lines = explode("\n", trim($file->content));
        $this->assertCount(2, $lines);
        $employee = explode(',', $lines[0]);
        $control = explode(',', $lines[1]);
        $this->assertCount(9, $employee);
        $this->assertCount(7, $control);
        $this->assertSame('EDR', $employee[0]);
        $this->assertSame('SCR', $control[0]);
        $this->assertSame('1', $control[5]);
        $this->assertSame('9000.00', $control[6]);
    }
}
