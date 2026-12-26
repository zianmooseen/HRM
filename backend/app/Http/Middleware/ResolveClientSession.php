<?php

namespace App\Http\Middleware;

use App\Models\PlatformClient;
use App\Services\Tenancy\TenantDatabaseManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;

class ResolveClientSession
{
    public function __construct(private TenantDatabaseManager $databases) {}

    public function handle(Request $request, Closure $next)
    {
        // 1. Only login can choose a client; subsequent requests use the server-side session.
        $login = $request->is('api/login');
        $client = null;
        if ($login) {
            $request->validate((new \App\Http\Requests\Auth\LoginRequest)->rules());
            $request->merge(['login' => trim($request->input('login') ?: $request->input('email'))]);
            $this->limitLogin($request);
            if ($request->filled('client_code')) {
                $client = PlatformClient::query()->where('client_code', $request->input('client_code'))->first();
                if (! $client || ($client->provisioning_status !== 'ready' || $client->maintenance_at)) {
                    throw ValidationException::withMessages(['login' => ['The provided credentials are incorrect.']]);
                }
                abort_unless($request->hasSession(), 422, 'Client login requires a browser session.');
            } else {
                $matches = app(\App\Services\Tenancy\DiscoverLogin::class)->matches($request);
                if (! $matches) {
                    throw ValidationException::withMessages(['login' => ['The provided credentials are incorrect.']]);
                }
                if (count($matches) > 1) {
                    return response()->json([
                        'success' => true, 'message' => 'Choose a company to continue.',
                        'data' => ['organization_options' => array_map(fn ($match) => ['id' => $match['id'], 'name' => $match['name']], $matches)],
                    ]);
                }
                $client = $matches[0]['client'];
                if ($client) {
                    abort_unless($request->hasSession(), 422, 'Client login requires a browser session.');
                }
            }
        } elseif ($request->hasSession() && $request->session()->has('auth_client_id')) {
            $client = PlatformClient::query()->find($request->session()->get('auth_client_id'));
            abort_unless($client, 401, 'The client session is no longer available.');
            abort_unless((int) $request->session()->get('auth_client_version') === $client->session_version, 401, 'Please sign in again.');
            abort_if($request->is('api/platform/*'), 403);
        }

        $handle = function (Request $request) use ($login, $next) {
            // Login validates fresh credentials. Existing sessions need the password
            // check inside the selected database, where the session user ID belongs.
            return ! $login && $request->attributes->get('sanctum')
                ? app(AuthenticateSession::class)->handle($request, $next)
                : $next($request);
        };

        if (! $client && ! $login) {
            return $handle($request);
        }
        // 2. Discard cached guards: user 1 in one database is not user 1 in another.
        Auth::forgetGuards();
        try {
            return $client
                ? $this->databases->run($client, fn () => $handle($request))
                : $handle($request);
        } finally {
            Auth::forgetGuards();
        }
    }

    private function limitLogin(Request $request): void
    {
        // Both sign-in paths share one budget before tenant selection or password verification.
        $ipKey = 'login:'.hash('sha256', (string) $request->ip());
        $key = $ipKey.':'.app(\App\Services\Tenancy\ClientLoginDirectory::class)->fingerprint($request->input('login'));
        $limiter = app(\Illuminate\Cache\RateLimiter::class);
        if ($limiter->tooManyAttempts($key, 20) || $limiter->tooManyAttempts($ipKey, 60)) {
            $seconds = max($limiter->availableIn($key), $limiter->availableIn($ipKey), 1);
            abort(429, 'Too many sign-in attempts. Please try again shortly.', ['Retry-After' => (string) $seconds]);
        }

        $limiter->hit($key, 60);
        $limiter->hit($ipKey, 60);
    }
}
