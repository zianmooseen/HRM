<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * The list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        'admin_password',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });
    }

    public function render($request, Throwable $e)
    {
        if ($request->is('api', 'api/*') || $request->expectsJson()) {
            if ($e instanceof ValidationException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $e->errors(),
                ], $e->status);
            }

            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ($e instanceof ModelNotFoundException || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 404)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resource not found.',
                ], 404);
            }

            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 409) {
                return response()->json(['success' => false, 'message' => $e->getMessage(), ...($e instanceof EmployeeVersionConflict ? ['code' => 'employee_version_conflict'] : [])], 409);
            }

            if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 403) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not authorized to perform this action.',
                ], 403);
            }

            if ($e instanceof HttpExceptionInterface && in_array($e->getStatusCode(), [405, 429, 503], true)) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() ?: match ($e->getStatusCode()) {
                        405 => 'Method not allowed.',
                        429 => 'Too many requests.',
                        503 => 'Service unavailable.',
                    },
                ], $e->getStatusCode(), $e->getHeaders());
            }
        }

        $response = parent::render($request, $e);
        if (! $request->is('api', 'api/*')) {
            return $response;
        }

        $message = match ($response->getStatusCode()) {
            400 => 'Bad request.',
            419 => 'Session expired. Refresh the page and try again.',
            500 => 'An unexpected server error occurred.',
            default => null,
        };

        if ($message !== null) {
            return response()->json(['success' => false, 'message' => $message], $response->getStatusCode(),
                array_diff_key($response->headers->all(), array_flip(['content-type', 'content-length'])));
        }

        return $response;
    }
}
