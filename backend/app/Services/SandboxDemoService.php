<?php

namespace App\Services;

use App\Support\BdTime;
use Illuminate\Http\Request;

/**
 * Toggleable Sandbox Sprint Demo Mode (paired with Dev Mode).
 *
 * Strictly gated so ONLY an authenticated Admin OR a request presenting the
 * server-side `DEV_MODE_ACCESS_KEY` (via `X-Meramot-Dev-Key` header or one-time
 * `?dev_key=` bootstrap) can enable Dev Mode or Sandbox Sprint Demo Mode.
 *
 * Defaults to OFF and never exposes OTPs or Dev controls to unauthorized users.
 */
class SandboxDemoService
{
    public const DEV_SESSION_KEY = 'dev_mode';
    public const AUTH_SESSION_KEY = 'dev_mode_authorized';
    public const SESSION_KEY = 'sandbox_demo_mode';
    public const OTPS_SESSION_KEY = 'sandbox_demo_otps';
    private const MAX_STORED_OTPS = 10;

    public static function canUseDemoMode(): bool
    {
        return (bool) config('app.demo_login_enabled', true);
    }

    public static function hasValidAccessKey(Request $request): bool
    {
        $configured = trim((string) config('app.dev_mode_access_key', ''));
        if (strlen($configured) < 16) {
            return false;
        }

        $supplied = trim((string) ($request->header('X-Meramot-Dev-Key') ?: $request->input('dev_key', '')));
        if ($supplied === '') {
            return false;
        }

        return hash_equals($configured, $supplied);
    }

    private static function isAdminUser(mixed $user): bool
    {
        if (!$user) {
            return false;
        }

        if (($user->role ?? null) !== 'admin') {
            return false;
        }

        return !(method_exists($user, 'isBanned') && $user->isBanned());
    }

    public static function isAuthorized(Request $request): bool
    {
        if (!self::canUseDemoMode()) {
            return false;
        }

        if (self::hasValidAccessKey($request)) {
            return true;
        }

        if ($request->hasSession() && $request->session()->get(self::AUTH_SESSION_KEY) === true) {
            return true;
        }

        return self::isAdminUser($request->user());
    }

    public static function canSeeDevControls(?Request $request = null): bool
    {
        if (!self::canUseDemoMode()) {
            return false;
        }

        if ($request && self::isAuthorized($request)) {
            return true;
        }

        try {
            if (session(self::AUTH_SESSION_KEY, false) === true) {
                return true;
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        return auth()->check() && self::isAdminUser(auth()->user());
    }

    public static function isDevModeEnabled(): bool
    {
        if (!self::canUseDemoMode()) {
            return false;
        }

        try {
            if (session(self::DEV_SESSION_KEY, false) !== true) {
                return false;
            }

            return session(self::AUTH_SESSION_KEY, false) === true
                || (auth()->check() && self::isAdminUser(auth()->user()));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function isEnabled(): bool
    {
        if (!self::canUseDemoMode()) {
            return false;
        }

        try {
            if (session(self::SESSION_KEY, false) !== true) {
                return false;
            }

            return session(self::AUTH_SESSION_KEY, false) === true
                || (auth()->check() && self::isAdminUser(auth()->user()));
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function setDevMode(Request $request, bool $enabled): bool
    {
        if (!self::canUseDemoMode()) {
            self::revokeSessionAuthorization($request);
            return false;
        }

        if (!$enabled) {
            $request->session()->put(self::DEV_SESSION_KEY, false);
            $request->session()->forget([self::SESSION_KEY, self::OTPS_SESSION_KEY]);
            return true;
        }

        if (!self::isAuthorized($request)) {
            return false;
        }

        if (self::hasValidAccessKey($request)) {
            $request->session()->put(self::AUTH_SESSION_KEY, true);
        }

        $request->session()->put(self::DEV_SESSION_KEY, true);
        return true;
    }

    public static function setEnabled(Request $request, bool $enabled, bool $syncDevMode = true): bool
    {
        if (!self::canUseDemoMode()) {
            self::revokeSessionAuthorization($request);
            return false;
        }

        if (!$enabled) {
            $request->session()->put(self::SESSION_KEY, false);
            $request->session()->forget(self::OTPS_SESSION_KEY);
            return true;
        }

        if (!self::isAuthorized($request)) {
            return false;
        }

        if (self::hasValidAccessKey($request)) {
            $request->session()->put(self::AUTH_SESSION_KEY, true);
        }

        $request->session()->put(self::SESSION_KEY, true);

        if ($syncDevMode) {
            $request->session()->put(self::DEV_SESSION_KEY, true);
        }

        return true;
    }

    public static function revokeSessionAuthorization(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget([
                self::AUTH_SESSION_KEY,
                self::DEV_SESSION_KEY,
                self::SESSION_KEY,
                self::OTPS_SESSION_KEY,
            ]);
        }
    }

    public static function recordOtp(
        string $channel,
        string $type,
        string $recipient,
        string $code,
        string $message = ''
    ): void {
        if (!self::isEnabled()) {
            return;
        }

        $cleanCode = trim($code);
        if ($cleanCode === '') {
            return;
        }

        try {
            $items = session(self::OTPS_SESSION_KEY, []);
            if (!is_array($items)) {
                $items = [];
            }

            array_unshift($items, [
                'id' => 'otp_' . bin2hex(random_bytes(4)),
                'channel' => strtoupper(trim($channel)),
                'type' => trim($type),
                'recipient' => trim($recipient),
                'code' => $cleanCode,
                'message' => trim($message),
                'created_at' => BdTime::format(now(), 'H:i:s'),
            ]);

            session([self::OTPS_SESSION_KEY => array_slice($items, 0, self::MAX_STORED_OTPS)]);
        } catch (\Throwable $e) {
            // Never disrupt caller flows if session store is unavailable
        }
    }

    public static function getOtps(): array
    {
        if (!self::isEnabled()) {
            return [];
        }

        try {
            $items = session(self::OTPS_SESSION_KEY, []);
            return is_array($items) ? array_values($items) : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function clearOtps(?Request $request = null): void
    {
        try {
            if ($request) {
                $request->session()->forget(self::OTPS_SESSION_KEY);
            } else {
                session()->forget(self::OTPS_SESSION_KEY);
            }
        } catch (\Throwable $e) {
            // Ignore
        }
    }
}
