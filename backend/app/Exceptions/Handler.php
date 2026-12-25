<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of exception types with their corresponding custom log levels.
     */
    protected $levels = [
        //
    ];

    /**
     * A list of the exception types that are not reported.
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->renderable(function (PostTooLargeException $e, $request) {
            $message = 'The uploaded files exceed the maximum request size (64 MB total). Please upload smaller photos or PDF documents.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'errors' => ['upload' => [$message]],
                ], 413);
            }

            return redirect()->back()->withErrors(['upload' => $message]);
        });

        $this->renderable(function (TokenMismatchException $e, Request $request) {
            return $this->handleTokenMismatch($request);
        });

        $this->renderable(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() === 419 || $e->getPrevious() instanceof TokenMismatchException) {
                return $this->handleTokenMismatch($request);
            }

            return null;
        });

        $this->reportable(function (Throwable $e) {
            //
        });
    }

    protected function handleTokenMismatch(Request $request)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'ok' => false,
                'requires_refresh' => true,
                'message' => 'Your session expired or the site was updated. Please refresh the page or sign in again.',
            ], 419);
        }

        if ($request->hasSession()) {
            $request->session()->regenerateToken();
        }

        $target = $this->resolveSafeTokenMismatchRedirect($request);

        return redirect()
            ->to($target)
            ->with('warning', 'Your session refreshed after a site update. Please try again.');
    }

    protected function resolveSafeTokenMismatchRedirect(Request $request): string
    {
        $isDeliveryFlow = $request->is('delivery')
            || $request->is('delivery/*')
            || $request->is('delivery-agent/*');

        $fallback = $isDeliveryFlow
            ? (Route::has('delivery.login') ? route('delivery.login') : url('/delivery/login'))
            : (Route::has('login') ? route('login') : url('/login'));

        $previous = $request->headers->get('referer');
        if (!is_string($previous) || trim($previous) === '') {
            $previous = $request->hasSession() ? $request->session()->previousUrl() : null;
        }

        if (!is_string($previous) || trim($previous) === '') {
            return $fallback;
        }

        $previous = trim($previous);
        if (
            str_starts_with($previous, '//')
            || str_contains($previous, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $previous) === 1
        ) {
            return $fallback;
        }

        $parsed = parse_url($previous);
        if ($parsed === false) {
            return $fallback;
        }

        if (isset($parsed['scheme'])) {
            if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true) || empty($parsed['host'])) {
                return $fallback;
            }
        }

        if (isset($parsed['user']) || isset($parsed['pass'])) {
            return $fallback;
        }

        if (isset($parsed['host']) && strcasecmp($parsed['host'], $request->getHost()) !== 0) {
            return $fallback;
        }

        $prevPath = '/' . ltrim((string) ($parsed['path'] ?? '/'), '/');
        $currentPath = '/' . ltrim($request->getPathInfo(), '/');

        if ($prevPath === $currentPath) {
            return $fallback;
        }

        return $prevPath . (!empty($parsed['query']) ? '?' . $parsed['query'] : '');
    }
}
