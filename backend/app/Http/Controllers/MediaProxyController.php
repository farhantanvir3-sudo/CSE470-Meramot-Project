<?php

namespace App\Http\Controllers;

use App\Models\RepairShop;
use Illuminate\Http\Request;

class MediaProxyController extends Controller
{
    private const CACHE_CONTROL = 'public, max-age=86400, immutable';
    private const CSP_HEADER = "default-src 'none'; sandbox";

    /**
     * Serve externalized raster data-URI shop logos with immutable HTTP caching
     * and strict security headers, or safely redirect valid http(s)/relative paths.
     * Route: GET /media/shops/{shop}/logo
     */
    public function shopLogo(RepairShop $shop, Request $request)
    {
        $raw = trim((string) ($shop->logo_url ?? ''));
        if ($raw === '' || preg_match('/[\x00-\x1F\x7F]/', $raw)) {
            abort(404);
        }

        if (preg_match('/^data:image\/(jpeg|jpg|png|webp|gif|avif);base64,([A-Za-z0-9+\/\s=]+)$/i', $raw, $matches)) {
            $ext = strtolower($matches[1]);
            $mime = $ext === 'jpg' ? 'image/jpeg' : ('image/' . $ext);
            $etag = '"' . md5($raw) . '"';

            $headers = [
                'Content-Type' => $mime,
                'ETag' => $etag,
                'Cache-Control' => self::CACHE_CONTROL,
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => self::CSP_HEADER,
            ];

            if ($this->matchesIfNoneMatch($request, $etag)) {
                return response('', 304, [
                    'ETag' => $etag,
                    'Cache-Control' => self::CACHE_CONTROL,
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Security-Policy' => self::CSP_HEADER,
                ]);
            }

            $binary = base64_decode(preg_replace('/\s+/', '', $matches[2]) ?? '', true);
            if ($binary === false || $binary === '') {
                abort(404);
            }

            $headers['Content-Length'] = (string) strlen($binary);

            return response($binary, 200, $headers);
        }

        if (preg_match('/^https?:\/\/[^\s]+$/i', $raw) && filter_var($raw, FILTER_VALIDATE_URL) !== false) {
            return redirect()->away($raw);
        }

        if (str_starts_with($raw, '/') && !str_starts_with($raw, '//') && !str_contains($raw, '\\')) {
            return redirect($raw);
        }

        abort(404);
    }

    private function matchesIfNoneMatch(Request $request, string $etag): bool
    {
        $ifNoneMatch = trim((string) $request->headers->get('If-None-Match', ''));
        if ($ifNoneMatch === '') {
            return false;
        }

        if ($ifNoneMatch === '*') {
            return true;
        }

        $targetCore = trim($etag, " \t\"");
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $cleaned = trim($candidate);
            if (str_starts_with($cleaned, 'W/')) {
                $cleaned = trim(substr($cleaned, 2));
            }
            if (trim($cleaned, " \t\"") === $targetCore) {
                return true;
            }
        }

        return false;
    }

    public function notFound()
    {
        abort(404);
    }
}
