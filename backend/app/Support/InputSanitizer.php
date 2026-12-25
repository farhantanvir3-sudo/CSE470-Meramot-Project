<?php

namespace App\Support;

class InputSanitizer
{
    private const BENGALI_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];
    private const ASCII_DIGITS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    /**
     * Remove invisible Unicode directional/zero-width characters and convert Bengali numerals.
     */
    public static function cleanUnicode(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }

        $cleaned = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $raw) ?? $raw;
        $cleaned = str_replace(self::BENGALI_DIGITS, self::ASCII_DIGITS, $cleaned);

        return trim($cleaned);
    }

    /**
     * Normalize a phone input string (strips spaces, dashes, parens, invisible bidi marks).
     */
    public static function sanitizePhone(?string $raw): ?string
    {
        $cleaned = self::cleanUnicode($raw);
        if ($cleaned === '') {
            return null;
        }

        // Convert international 00880 prefix to +880 when present.
        if (str_starts_with($cleaned, '00880')) {
            $cleaned = '+' . substr($cleaned, 2);
        }

        // Strip common visual phone formatting punctuation while preserving unexpected letters
        // so malformed strings fail strict validation rather than silently passing.
        $normalized = str_replace([' ', '-', '(', ')', "\t", "\r", "\n", "\u{00A0}", '.'], '', $cleaned);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Validate a normalized or raw Bangladeshi mobile number.
     */
    public static function isValidBdPhone(?string $raw): bool
    {
        return self::canonicalBdPhone($raw) !== null;
    }

    /**
     * Return the canonical 11-digit Bangladeshi mobile number (`01XXXXXXXXX`) or null if invalid.
     */
    public static function canonicalBdPhone(?string $raw): ?string
    {
        $phone = self::sanitizePhone($raw);
        if ($phone === null) {
            return null;
        }

        if (preg_match('/^(?:\+?88)?(01[3-9]\d{8})$/', $phone, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Validate a realistic applicant/person full name (English or Bengali letters, spaces, ., ', -).
     * Rejects digits, symbols, repeated characters, keyboard mash, placeholders, and vowel-less gibberish.
     */
    public static function isValidPersonName(?string $raw): bool
    {
        $cleaned = preg_replace('/\s+/u', ' ', self::cleanUnicode($raw)) ?? '';
        if ($cleaned === '') {
            return false;
        }

        $len = mb_strlen($cleaned);
        if ($len < 3 || $len > 80) {
            return false;
        }

        // Explicitly reject ASCII and Bengali digits.
        if (preg_match('/[\d\x{09E6}-\x{09EF}]/u', $cleaned) === 1) {
            return false;
        }

        // Allow Latin letters, Bengali letters/marks (excluding digits), spaces, dots, apostrophes, and hyphens.
        if (preg_match('/^[A-Za-z\x{0981}-\x{09E3}\x{09F0}-\x{09F1}][A-Za-z\x{0981}-\x{09E3}\x{09F0}-\x{09F1}\s.\'\-]*$/u', $cleaned) !== 1) {
            return false;
        }

        // Must contain at least two letters overall.
        $lettersOnly = preg_replace('/[^\p{L}]/u', '', $cleaned) ?? '';
        if (mb_strlen($lettersOnly) < 2) {
            return false;
        }

        // Reject 4 or more identical consecutive characters (e.g., "aaaa", "zzzz").
        $lower = mb_strtolower($cleaned);
        if (preg_match('/(.)\1{3,}/u', $lower) === 1) {
            return false;
        }

        // Reject obvious placeholder / junk names.
        $placeholderSet = [
            'test', 'testing', 'test user', 'demo', 'demo user',
            'asdf', 'asdasd', 'qwerty', 'qwert', 'zxcv', 'zxcvb', 'hjkl',
            'fake', 'fake name', 'none', 'null', 'undefined', 'unknown',
            'admin', 'user', 'rider', 'name', 'abc', 'abcd', 'xyz', 'aaa', 'bbb',
        ];
        $compactLower = trim(preg_replace('/[.\'\-]+/', ' ', $lower) ?? $lower);
        $compactLower = preg_replace('/\s+/u', ' ', $compactLower) ?? $compactLower;
        if (in_array($compactLower, $placeholderSet, true)) {
            return false;
        }

        // Reject common keyboard-mash sequences anywhere inside the name.
        $mashPatterns = [
            'asdf', 'sdfg', 'dfgh', 'fghj', 'ghjk', 'hjkl',
            'qwer', 'wert', 'erty', 'rtyu', 'tyui', 'yuio', 'uiop',
            'zxcv', 'xcvb', 'cvbn', 'vbnm', 'lkjh', 'kjhg', 'poiu', 'mnbv',
            'abcdef', 'bcdefg', 'qwerty',
        ];
        foreach ($mashPatterns as $mash) {
            if (str_contains($lower, $mash)) {
                return false;
            }
        }

        // Split on whitespace/punctuation and reject absurdly long words or vowel-less Latin consonant soup (>=5 chars).
        $tokens = preg_split('/[\s.\'\-]+/u', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($tokens as $tok) {
            if (mb_strlen($tok) > 25) {
                return false;
            }
            if (preg_match('/^[A-Za-z]{5,}$/', $tok) === 1 && preg_match('/[aeiouyAEIOUY]/', $tok) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Strip whitespace, dashes, and invisible marks around digit-based IDs (NID, OTP, etc.).
     */
    public static function sanitizeDigits(?string $raw): ?string
    {
        $cleaned = self::cleanUnicode($raw);
        if ($cleaned === '') {
            return null;
        }

        $normalized = preg_replace('/[\s\-_]+/', '', $cleaned) ?? $cleaned;

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Validate Bangladesh National ID format (10-digit Smart NID, 13-digit, or 17-digit).
     */
    public static function isValidNid(?string $raw): bool
    {
        $nid = self::sanitizeDigits($raw);
        if ($nid === null) {
            return false;
        }

        return preg_match('/^(?:\d{10}|\d{13}|\d{17})$/', $nid) === 1;
    }

    /**
     * Mask a National ID for privacy-safe rider profile display (e.g., 19*******1011).
     */
    public static function maskNid(?string $raw): string
    {
        $nid = self::sanitizeDigits($raw);
        if ($nid === null) {
            return '—';
        }

        $len = mb_strlen($nid);
        if ($len > 6) {
            return mb_substr($nid, 0, 2) . str_repeat('*', $len - 6) . mb_substr($nid, -4);
        }

        if ($len > 2) {
            return str_repeat('*', $len - 2) . mb_substr($nid, -2);
        }

        return str_repeat('*', $len);
    }
}
