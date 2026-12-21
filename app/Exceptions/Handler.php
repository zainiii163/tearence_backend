<?php

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     *
     * @var array<class-string<\Throwable>, \Psr\Log\LogLevel::*>
     */
    protected $levels = [
        //
    ];

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<\Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Admin panel (Clive, Oct 2026): signed-in admins see what failed instead of a bare
        // "500 Server Error", so problems can be reported and fixed quickly.
        $this->renderable(function (Throwable $e, $request) {
            if ($request->is('api/*')
                && ! $e instanceof HttpExceptionInterface
                && ! $e instanceof ValidationException
                && ! $e instanceof AuthenticationException
                && ! $e instanceof AuthorizationException) {
                $correlationId = $request->attributes->get('correlation_id')
                    ?: (string) \Illuminate\Support\Str::uuid();
                Log::error('Unhandled API exception', [
                    'correlation_id' => $correlationId,
                    'exception' => $e,
                ]);

                return response()->json([
                    'status' => 'Error',
                    'message' => 'We could not complete that request right now. Please try again.',
                    'data' => null,
                    'correlation_id' => $correlationId,
                ], 500)->header('X-Correlation-ID', $correlationId);
            }

            if ($e instanceof HttpExceptionInterface
                || $e instanceof ValidationException
                || $e instanceof AuthenticationException
                || $e instanceof AuthorizationException
                || ! $this->isAdminPanelRequest($request)
                || ! auth('admin-web')->check()) {
                return null;
            }

            $message = e(\Illuminate\Support\Str::limit($e->getMessage(), 600));
            $where = e(class_basename($e).' in '.basename($e->getFile()).':'.$e->getLine());

            return response(
                '<div style="font-family:system-ui,sans-serif;padding:24px;max-width:720px;margin:auto">'
                .'<h2 style="margin:0 0 8px;color:#b91c1c">Something went wrong</h2>'
                ."<p style=\"margin:0 0 12px\">{$message}</p>"
                ."<p style=\"margin:0;color:#64748b;font-size:13px\">{$where}. Please send this message to support.</p>"
                .'</div>',
                500
            );
        });
    }

    private function isAdminPanelRequest($request): bool
    {
        if ($request->is('admin', 'admin/*')) {
            return true;
        }

        return $request->is('livewire/*')
            && str_contains((string) $request->headers->get('referer'), '/admin');
    }
}
