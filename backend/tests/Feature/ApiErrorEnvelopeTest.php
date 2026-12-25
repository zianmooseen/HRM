<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiErrorEnvelopeTest extends TestCase
{
    use RefreshDatabase;
    public function test_explicit_and_discovered_login_share_one_rate_budget(): void
    {
        $this->seed(\Database\Seeders\RoleAndPermissionSeeder::class);
        $credentials = ['login' => 'synthetic.unknown', 'password' => 'qa-synthetic-password'];
        for ($index = 0; $index < 20; $index++) {
            $this->postJson('/api/login', $credentials + ($index % 2 ? ['client_code' => 'qa-unavailable'] : []))->assertUnprocessable();
        }

        $this->postJson('/api/login', $credentials)->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_api_errors_are_json_without_an_accept_header_and_keep_retry_headers(): void
    {
        Route::get('/api/qa-envelope/bad-request', fn () => abort(400));
        Route::get('/api/qa-envelope/csrf', fn () => throw new TokenMismatchException);
        Route::get('/api/qa-envelope/unavailable', fn () => abort(503, '', ['Retry-After' => '45']));

        foreach (['bad-request' => 400, 'csrf' => 419, 'unavailable' => 503] as $route => $status) {
            $result = $this->get('/api/qa-envelope/'.$route)->assertStatus($status)->assertJsonPath('success', false);
            if ($status === 503) {
                $result->assertHeader('Retry-After', '45');
            }
        }
    }

    public function test_api_server_error_has_a_safe_message_while_web_keeps_html(): void
    {
        Route::get('/api/qa-envelope/failure', fn () => throw new \RuntimeException('Synthetic internal detail'));
        Route::get('/qa-envelope/failure', fn () => abort(500));

        $this->getJson('/api/qa-envelope/failure')->assertStatus(500)
            ->assertExactJson(['success' => false, 'message' => 'An unexpected server error occurred.']);
        $this->get('/qa-envelope/failure')->assertStatus(500)->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
