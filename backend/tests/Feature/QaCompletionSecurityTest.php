<?php

namespace Tests\Feature;

use App\Models\Document;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StoryTestCase;

class QaCompletionSecurityTest extends StoryTestCase
{
    public function test_sec_009_debug_disabled_error_response_hides_exception_and_secrets(): void
    {
        config(['app.debug' => false]);
        Storage::fake('local');
        $event = 'eloquent.creating: '.Document::class;
        Event::listen($event, function () {
            throw new \RuntimeException('QA_INTERNAL_DIAGNOSTIC_SECRET');
        });
        try {
            $response = $this->post('/api/documents', ['employee_id' => $this->employee->id, 'document_type' => 'medical_certificate',
                'file' => UploadedFile::fake()->create('qa.pdf', 2, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(500);
            $this->assertStringNotContainsString('QA_INTERNAL_DIAGNOSTIC_SECRET', $response->getContent());
            $this->assertStringNotContainsString('stack', strtolower($response->getContent()));
            $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
            $this->assertArrayNotHasKey('trace', $response->json());
            $this->assertArrayNotHasKey('exception', $response->json());
        } finally {
            Event::forget($event);
        }
    }

    #[DataProvider('tokenStates')]
    public function test_sec_013_revoked_or_expired_personal_access_token_cannot_authenticate(string $state): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            $this->markTestSkipped('SEC-013: personal access token issuance/storage is not implemented. Real cookie session expiry is covered separately by AUTH-013.');
        }
        $user = $this->actor;
        $token = $user->createToken('QA disposable token', ['*'], $state === 'expired' ? now()->subMinute() : now()->addHour());
        if ($state === 'revoked') {
            $token->accessToken->delete();
        }
        app('auth')->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token->plainTextToken)->getJson('/api/me')->assertUnauthorized();
    }

    public static function tokenStates(): array
    {
        return ['revoked' => ['revoked'], 'expired' => ['expired']];
    }
}
