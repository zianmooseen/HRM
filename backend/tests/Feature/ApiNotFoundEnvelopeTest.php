<?php

namespace Tests\Feature;

use Tests\Support\StoryTestCase;

class ApiNotFoundEnvelopeTest extends StoryTestCase
{
    public function test_unlinked_self_profile_returns_a_safe_not_found_envelope(): void
    {
        $this->signIn('employee', 'self');
        $this->getJson('/api/self/profile')->assertNotFound()->assertExactJson([
            'success' => false, 'message' => 'Resource not found.',
        ]);
    }

    public function test_missing_employee_route_binding_returns_the_same_envelope(): void
    {
        $this->getJson('/api/employees/999999')->assertNotFound()->assertExactJson([
            'success' => false, 'message' => 'Resource not found.',
        ]);
    }
}
