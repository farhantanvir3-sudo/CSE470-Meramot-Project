<?php

namespace App\Http\Controllers;

use App\Models\RepairShop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MediaProxyController extends Controller
{
    private const CACHE_CONTROL = 'public, max-age=86400, immutable';
    private const IMMUTABLE_VERSIONED_CACHE = 'public, max-age=31536000, immutable';
    private const CSP_HEADER = "default-src 'none'; sandbox";

    /**
     * Serve externalized raster data-URI shop logos with immutable HTTP caching,
     * optional aspect-preserving GD downscaling (`?w=48..512`), and strict security headers.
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
            $origMime = $ext === 'jpg' ? 'image/jpeg' : ('image/' . $ext);
            $requestedWidth = $request->has('w') && is_numeric($request->query('w'))
                ? max(48, min(512, (int) $request->query('w')))
                : null;
            $cacheControl = $request->filled('v') ? self::IMMUTABLE_VERSIONED_CACHE : self::CACHE_CONTROL;
            $etag = '"' . md5($raw . ($requestedWidth !== null ? ('-w' . $requestedWidth) : '')) . '"';

            if ($this->matchesIfNoneMatch($request, $etag)) {
                return response('', 304, [
                    'ETag' => $etag,
                    'Cache-Control' => $cacheControl,
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Security-Policy' => self::CSP_HEADER,
                ]);
            }

            $binary = base64_decode(preg_replace('/\s+/', '', $matches[2]) ?? '', true);
            if ($binary === false || $binary === '') {
                abort(404);
            }

            $outMime = $origMime;
            $outBinary = $binary;
            if ($requestedWidth !== null && function_exists('imagecreatefromstring')) {
                $computeResized = function () use ($binary, $origMime, $requestedWidth): array {
                    return $this->resizeRasterBinary($binary, $origMime, $requestedWidth);
                };
                $resized = app()->environment('testing')
                    ? $computeResized()
                    : Cache::remember(
                        'meramot.shop_logo.' . md5($raw) . '.w' . $requestedWidth,
                        86400,
                        $computeResized
                    );
                $outBinary = $resized['binary'];
                $outMime = $resized['mime'];
            }

            return response($outBinary, 200, [
                'Content-Type' => $outMime,
                'Content-Length' => (string) strlen($outBinary),
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => self::CSP_HEADER,
            ]);
        }

        if (preg_match('/^https?:\/\/[^\s]+$/i', $raw) && filter_var($raw, FILTER_VALIDATE_URL) !== false) {
            return redirect()->away($raw);
        }

        if (str_starts_with($raw, '/') && !str_starts_with($raw, '//') && !str_contains($raw, '\\')) {
            return redirect($raw);
        }

        abort(404);
    }

    /**
     * Downscale a raster image binary preserving aspect ratio & transparency. Never upscales.
     *
     * @return array{binary: string, mime: string}
     */
    private function resizeRasterBinary(string $binary, string $origMime, int $maxWidth): array
    {
        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return ['binary' => $binary, 'mime' => $origMime];
        }

        $origW = imagesx($src);
        $origH = imagesy($src);
        if ($origW <= 0 || $origH <= 0) {
            imagedestroy($src);
            return ['binary' => $binary, 'mime' => $origMime];
        }

        $targetW = $origW > $maxWidth ? $maxWidth : $origW;
        $targetH = max(1, (int) round($origH * ($targetW / $origW)));

        // Skip re-encoding if already small enough and no width reduction needed
        if ($origW <= $maxWidth && strlen($binary) <= 12288) {
            imagedestroy($src);
            return ['binary' => $binary, 'mime' => $origMime];
        }

        $dst = imagecreatetruecolor($targetW, $targetH);
        if ($dst === false) {
            imagedestroy($src);
            return ['binary' => $binary, 'mime' => $origMime];
        }

        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $transparent);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);
        imagedestroy($src);

        ob_start();
        if (function_exists('imagewebp')) {
            imagewebp($dst, null, 82);
            $outMime = 'image/webp';
        } elseif ($origMime === 'image/jpeg') {
            imagejpeg($dst, null, 82);
            $outMime = 'image/jpeg';
        } else {
            imagepng($dst, null, 7);
            $outMime = 'image/png';
        }
        $encoded = ob_get_clean();
        imagedestroy($dst);

        if (!is_string($encoded) || $encoded === '') {
            return ['binary' => $binary, 'mime' => $origMime];
        }

        return ['binary' => $encoded, 'mime' => $outMime];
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
