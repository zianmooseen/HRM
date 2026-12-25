<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class MoneyPrecisionTest extends StoryTestCase
{
    #[DataProvider('amounts')]
    public function test_employee_salary_validates_cents_and_round_trips(?string $input, ?string $expected): void
    {
        $payload = $this->employeePayload(['employee_code' => 'QA-CENTS', 'basic_salary' => $input, 'monthly_salary' => $input]);
        $response = $this->postJson('/api/employees', $payload);
        if ($expected === null && $input !== null) {
            $response->assertUnprocessable()->assertJsonValidationErrors(['basic_salary', 'monthly_salary']);
            $this->assertDatabaseMissing('employees', ['employee_code' => 'QA-CENTS']);

            return;
        }

        $id = $response->assertCreated()->assertJsonPath('data.employee.basic_salary', $expected)->json('data.employee.id');
        $this->getJson('/api/employees/'.$id)->assertOk()->assertJsonPath('data.employee.monthly_salary', $expected);
    }

    public static function amounts(): array
    {
        return [
            'zero' => ['0', '0.00'], 'one cent' => ['0.01', '0.01'], 'half' => ['1000.50', '1000.50'],
            'ninety-nine cents' => ['9000.99', '9000.99'], 'maximum' => ['9999999999.99', '9999999999.99'],
            'overflow' => ['10000000000.00', null], 'excess precision' => ['1.001', null],
            'negative' => ['-0.01', null], 'empty optional' => [null, null],
        ];
    }
}
