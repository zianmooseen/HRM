<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Api\Concerns\RespondsWithApiEnvelope;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Services\Tenancy\ClientLoginDirectory;
use App\Services\Tenancy\TenantDatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class AuthenticatedSessionController extends Controller
{
    use RespondsWithApiEnvelope;

    public function store(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();
        $login = trim($data['login'] ?? $data['email']);
        if ($request->filled('client_code')) {
            // Mirror DiscoverLogin's stricter throttling when explicit client_code bypasses discovery.
            $ipKey = 'login-explicit:'.hash('sha256', (string) $request->ip());
            $key = $ipKey.':'.app(ClientLoginDirectory::class)->fingerprint($login);
            abort_if(
                RateLimiter::tooManyAttempts($key, 20) || RateLimiter::tooManyAttempts($ipKey, 60),
                429,
                'Too many sign-in attempts. Please try again shortly.'
            );
            RateLimiter::hit($key, 60);
            RateLimiter::hit($ipKey, 60);
        }
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        $credentials = [
            $field => $login,
            'password' => $data['password'],
            'status' => 'active',
            'platform_user_id' => null,
        ];

        // Feature flow step 1: validate username/email credentials before a session is regenerated.
        if (! Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! app(TenantDatabaseManager::class)->current()
            && ! \App\Services\Tenancy\SchemaLayout::legacyTestSchema()
            && ! Auth::guard('web')->user()->hasRole('super_admin')) {
            Auth::guard('web')->logout();
            throw ValidationException::withMessages(['client_code' => ['Enter your company client code to sign in.']]);
        }

        // Feature flow step 2: regenerate browser sessions when Sanctum has attached one.
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $client = app(TenantDatabaseManager::class)->current();
            if ($client) {
                $request->session()->put('auth_client_id', $client->id);
                $request->session()->put('auth_client_version', $client->session_version);
            } else {
                $request->session()->forget(['auth_client_id', 'auth_client_version']);
            }
        }

        $user = Auth::guard('web')->user()->load('roles.permissions', 'scopedCompanies');

        // Feature flow step 3: return the role and permission payload needed by the Nuxt shell.
        return $this->success('Authenticated successfully.', [
            'user' => new UserResource($user),
        ]);
    }

    public function destroy(): JsonResponse
    {
        Auth::guard('web')->logout();

        if (request()->hasSession()) {
            request()->session()->invalidate();
            request()->session()->regenerateToken();
        }

        return $this->success('Logged out successfully.');
    }
}
