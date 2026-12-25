<?php

namespace App\Support;

use Carbon\Carbon;
use DateTimeInterface;

class BdTime
{
    public static function tz(): string
    {
        $tz = trim((string) config('app.display_timezone', 'Asia/Dhaka'));

        return $tz !== '' ? $tz : 'Asia/Dhaka';
    }

    public static function parse(mixed $dt): ?Carbon
    {
        if ($dt === null || $dt === '') {
            return null;
        }

        $displayTz = self::tz();

        if ($dt instanceof Carbon) {
            return $dt->copy()->setTimezone($displayTz);
        }

        if ($dt instanceof DateTimeInterface) {
            return Carbon::instance($dt)->setTimezone($displayTz);
        }

        if (is_int($dt) || (is_string($dt) && is_numeric($dt))) {
            return Carbon::createFromTimestamp((int) $dt, 'UTC')->setTimezone($displayTz);
        }

        if (is_string($dt)) {
            $trimmed = trim($dt);
            if ($trimmed === '') {
                return null;
            }

            try {
                $storageTz = trim((string) config('app.timezone', 'UTC')) ?: 'UTC';

                return Carbon::parse($trimmed, $storageTz)->setTimezone($displayTz);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    public static function format(mixed $dt, string $format = 'd M Y, g:i A', string $fallback = '—'): string
    {
        $carbon = self::parse($dt);

        return $carbon ? $carbon->format($format) : $fallback;
    }
}
