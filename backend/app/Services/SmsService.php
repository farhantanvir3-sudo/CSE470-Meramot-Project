<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ============================================================================
 * BulkSMS BD Transactional SMS & Phone OTP Service (Feature R14)
 * ============================================================================
 * Assigned Developer: Farhan Tanvir [Student ID: 22299179] (Team Lead)
 * Dispatches 6-digit phone verification OTPs and marketplace SMS alerts via
 * BulkSMS BD HTTP POST API (`/api/smsapi`, `/api/smsapimany`, `/api/getBalanceApi`),
 * with automatic sandbox simulation when testing, on demo numbers, or when
 * IP whitelisting / credit balance prevents live carrier delivery.
 * ============================================================================
 */
class SmsService
{
    public const DEFAULT_SMS_URL = 'http://bulksmsbd.net/api/smsapi';
    public const DEFAULT_SMS_MANY_URL = 'http://bulksmsbd.net/api/smsapimany';
    public const DEFAULT_BALANCE_URL = 'http://bulksmsbd.net/api/getBalanceApi';

    public const ERROR_CODE_MAP = [
        202  => 'SMS Submitted Successfully',
        1001 => 'Invalid Number',
        1002 => 'Sender ID not correct or disabled',
        1003 => 'Please Required all fields / Contact System Administrator',
        1005 => 'Internal Error',
        1006 => 'Balance Validity Not Available',
        1007 => 'Balance Insufficient',
        1011 => 'User ID not found',
        1012 => 'Masking SMS must be sent in Bengali',
        1013 => 'Sender ID has not found Gateway by API key',
        1014 => 'Sender Type Name not found using this sender by API key',
        1015 => 'Sender ID has not found Any Valid Gateway by API key',
        1016 => 'Sender Type Name Active Price Info not found by this sender ID',
        1017 => 'Sender Type Name Price Info not found by this sender ID',
        1018 => 'The Owner of this Account is disabled',
        1019 => 'The Sender Type Name Price of this Account is disabled',
        1020 => 'The parent of this account is not found',
        1021 => 'The parent active Sender Type Name price of this account is not found',
        1031 => 'Your Account Not Verified, Please Contact Administrator',
        1032 => 'IP Not whitelisted',
    ];

    public function normalizeBangladeshiPhone(string $rawPhone): string
    {
        $digits = preg_replace('/\D+/', '', trim($rawPhone)) ?? '';
        if (str_starts_with($digits, '01') && strlen($digits) === 11) {
            return '88' . $digits;
        }
        return $digits;
    }

    public function isDemoOrPlaceholderPhone(string $normalizedDigits): bool
    {
        if ($normalizedDigits === '') {
            return true;
        }

        $local = str_starts_with($normalizedDigits, '88')
            ? substr($normalizedDigits, 2)
            : $normalizedDigits;

        $demoPrefixes = [
            '0170000',
            '0171100',
            '0180000',
            '0190000',
            '0160000',
            '0150000',
            '0130000',
        ];

        foreach ($demoPrefixes as $prefix) {
            if (str_starts_with($local, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function isPlaceholderKey(string $apiKey): bool
    {
        $trimmed = strtolower(trim($apiKey));
        return $trimmed === ''
            || str_starts_with($trimmed, 'your_')
            || str_contains($trimmed, 'placeholder')
            || $trimmed === 'changeme';
    }

    public function sanitizeMessage(string $message): string
    {
        // BulkSMS BD WAF note: avoid straight ASCII single quotes (') in outbound payloads.
        return str_replace("'", '', trim($message));
    }

    protected function isTestingSimulationForced(): bool
    {
        return app()->environment('testing') && !config('services.bulksms.allow_in_testing', false);
    }

    protected function extractResponseCode($response, mixed $json): ?int
    {
        if (is_array($json) && isset($json['response_code']) && is_numeric($json['response_code'])) {
            return (int) $json['response_code'];
        }

        $body = trim((string) $response->body());
        if ($body !== '' && ctype_digit($body)) {
            return (int) $body;
        }

        return null;
    }

    public function sendSms(
        string $toPhone,
        string $message,
        string $eventKey = 'SMS_NOTIFICATION',
        ?int $repairRequestId = null,
        ?int $deliveryJobId = null,
        bool $forceSimulate = false,
        bool $strictLive = false
    ): array {
        $digits = $this->normalizeBangladeshiPhone($toPhone);
        if ($digits === '') {
            return ['sent' => false, 'simulated' => false, 'reason' => 'missing_phone'];
        }

        $wireMessage = $this->sanitizeMessage($message);
        $apiKey = (string) config('services.bulksms.api_key', '');
        $senderId = (string) config('services.bulksms.sender_id', '8809648908088');
        $simulateConfig = (bool) config('services.bulksms.simulate', false);
        $smsUrl = (string) config('services.bulksms.sms_url', self::DEFAULT_SMS_URL);

        $shouldSimulate = $forceSimulate
            || $this->isTestingSimulationForced()
            || $simulateConfig
            || $this->isPlaceholderKey($apiKey)
            || $this->isDemoOrPlaceholderPhone($digits);

        if ($shouldSimulate) {
            $simRef = 'SIM-SMS-' . strtoupper(substr(md5($digits . microtime(true) . $eventKey), 0, 10));
            $this->recordLog(
                $digits,
                $eventKey,
                $wireMessage,
                'SENT',
                $simRef,
                'BulkSMSBD (Simulated)',
                $repairRequestId,
                $deliveryJobId
            );

            return [
                'sent' => true,
                'simulated' => true,
                'code' => 202,
                'provider_ref' => $simRef,
                'reason' => $this->isPlaceholderKey($apiKey) ? 'simulated_no_api_key' : 'simulated_sandbox_mode',
            ];
        }

        try {
            $response = Http::asForm()->timeout(8)->post($smsUrl, [
                'api_key' => $apiKey,
                'type' => 'text',
                'senderid' => $senderId,
                'number' => $digits,
                'message' => $wireMessage,
            ]);

            $json = $response->json();
            $code = $this->extractResponseCode($response, $json) ?? 1005;

            if ($code === 202) {
                $messageId = (string) ($json['message_id'] ?? ('bulksms_' . uniqid()));
                $this->recordLog(
                    $digits,
                    $eventKey,
                    $wireMessage,
                    'SENT',
                    $messageId,
                    'BulkSMSBD',
                    $repairRequestId,
                    $deliveryJobId
                );

                return [
                    'sent' => true,
                    'simulated' => false,
                    'code' => 202,
                    'provider_ref' => $messageId,
                    'response' => $json ?? $response->body(),
                ];
            }

            // Graceful fallback to simulated sandbox delivery when account lacks IP whitelist (1032) or credits (1007)
            // — skipped when $strictLive is enabled (e.g. real OTP flows must fail loudly instead of simulating).
            if (!$strictLive && in_array($code, [1006, 1007, 1031, 1032], true)) {
                $fallbackReason = self::ERROR_CODE_MAP[$code] ?? ('Code ' . $code);
                $simRef = 'SIM-SMS-' . $code . '-' . strtoupper(substr(md5($digits . microtime(true)), 0, 8));
                Log::info("[SmsService] BulkSMS BD returned {$code} ({$fallbackReason}); recorded simulated fallback {$simRef}.");

                $this->recordLog(
                    $digits,
                    $eventKey,
                    $wireMessage,
                    'SENT',
                    $simRef,
                    'BulkSMSBD (Simulated)',
                    $repairRequestId,
                    $deliveryJobId
                );

                return [
                    'sent' => true,
                    'simulated' => true,
                    'code' => $code,
                    'provider_ref' => $simRef,
                    'reason' => $fallbackReason,
                ];
            }

            $apiError = is_array($json) && !empty($json['error_message']) ? (string) $json['error_message'] : null;
            $errorDetail = $apiError ?? (self::ERROR_CODE_MAP[$code] ?? 'SMS gateway rejected request');
            Log::warning("[SmsService] BulkSMS BD rejected {$eventKey} to {$digits} with code {$code}: {$errorDetail}");
            $this->recordLog(
                $digits,
                $eventKey,
                $wireMessage,
                'FAILED',
                'ERR-' . $code,
                'BulkSMSBD',
                $repairRequestId,
                $deliveryJobId
            );

            return [
                'sent' => false,
                'simulated' => false,
                'code' => $code,
                'reason' => $errorDetail,
                'response' => $json ?? $response->body(),
            ];
        } catch (\Throwable $e) {
            if ($strictLive) {
                Log::warning('[SmsService] Strict live SMS connection failed: ' . $e->getMessage());
                $this->recordLog(
                    $digits,
                    $eventKey,
                    $wireMessage,
                    'FAILED',
                    'ERR-NETWORK',
                    'BulkSMSBD',
                    $repairRequestId,
                    $deliveryJobId
                );

                return [
                    'sent' => false,
                    'simulated' => false,
                    'code' => 502,
                    'reason' => 'SMS gateway connection failed',
                ];
            }

            Log::warning('[SmsService] Live SMS connection failed, falling back to simulated log: ' . $e->getMessage());
            $simRef = 'SIM-SMS-OFFLINE-' . strtoupper(substr(md5($digits . microtime(true)), 0, 8));
            $this->recordLog(
                $digits,
                $eventKey,
                $wireMessage,
                'SENT',
                $simRef,
                'BulkSMSBD (Simulated)',
                $repairRequestId,
                $deliveryJobId
            );

            return [
                'sent' => true,
                'simulated' => true,
                'code' => 202,
                'provider_ref' => $simRef,
                'reason' => 'network_fallback_simulated',
            ];
        }
    }

    /**
     * One-to-Many batch SMS dispatch via BulkSMS BD `/api/smsapi`.
     */
    public function sendBulkSms(
        array $phones,
        string $message,
        string $eventKey = 'SMS_BROADCAST',
        ?int $repairRequestId = null,
        ?int $deliveryJobId = null,
        bool $forceSimulate = false
    ): array {
        $normalized = [];
        foreach ($phones as $rawPhone) {
            $digits = $this->normalizeBangladeshiPhone((string) $rawPhone);
            if ($digits !== '') {
                $normalized[$digits] = $digits;
            }
        }
        $uniquePhones = array_values($normalized);

        if ($uniquePhones === []) {
            return [
                'sent' => false,
                'simulated' => false,
                'reason' => 'missing_phone',
                'live_count' => 0,
                'simulated_count' => 0,
                'recipients' => [],
            ];
        }

        $wireMessage = $this->sanitizeMessage($message);
        $apiKey = (string) config('services.bulksms.api_key', '');
        $senderId = (string) config('services.bulksms.sender_id', '8809648908088');
        $simulateConfig = (bool) config('services.bulksms.simulate', false);
        $smsUrl = (string) config('services.bulksms.sms_url', self::DEFAULT_SMS_URL);

        $globalSimulate = $forceSimulate
            || $this->isTestingSimulationForced()
            || $simulateConfig
            || $this->isPlaceholderKey($apiKey);

        $simNumbers = [];
        $liveNumbers = [];
        foreach ($uniquePhones as $digits) {
            if ($globalSimulate || $this->isDemoOrPlaceholderPhone($digits)) {
                $simNumbers[] = $digits;
            } else {
                $liveNumbers[] = $digits;
            }
        }

        $recipients = [];
        foreach ($simNumbers as $idx => $digits) {
            $simRef = 'SIM-SMS-' . strtoupper(substr(md5($digits . microtime(true) . $eventKey . $idx), 0, 10));
            $this->recordLog(
                $digits,
                $eventKey,
                $wireMessage,
                'SENT',
                $simRef,
                'BulkSMSBD (Simulated)',
                $repairRequestId,
                $deliveryJobId
            );
            $recipients[] = [
                'to' => $digits,
                'sent' => true,
                'simulated' => true,
                'provider_ref' => $simRef,
            ];
        }

        if ($liveNumbers === []) {
            return [
                'sent' => true,
                'simulated' => true,
                'code' => 202,
                'provider_ref' => $recipients[0]['provider_ref'] ?? null,
                'reason' => $this->isPlaceholderKey($apiKey) ? 'simulated_no_api_key' : 'simulated_sandbox_mode',
                'live_count' => 0,
                'simulated_count' => count($simNumbers),
                'recipients' => $recipients,
            ];
        }

        try {
            $response = Http::asForm()->timeout(10)->post($smsUrl, [
                'api_key' => $apiKey,
                'type' => 'text',
                'senderid' => $senderId,
                'number' => implode(',', $liveNumbers),
                'message' => $wireMessage,
            ]);

            $json = $response->json();
            $code = $this->extractResponseCode($response, $json) ?? 1005;

            if ($code === 202) {
                $messageId = (string) ($json['message_id'] ?? ('bulksms_' . uniqid()));
                foreach ($liveNumbers as $digits) {
                    $this->recordLog(
                        $digits,
                        $eventKey,
                        $wireMessage,
                        'SENT',
                        $messageId,
                        'BulkSMSBD',
                        $repairRequestId,
                        $deliveryJobId
                    );
                    $recipients[] = [
                        'to' => $digits,
                        'sent' => true,
                        'simulated' => false,
                        'provider_ref' => $messageId,
                    ];
                }

                return [
                    'sent' => true,
                    'simulated' => false,
                    'code' => 202,
                    'provider_ref' => $messageId,
                    'live_count' => count($liveNumbers),
                    'simulated_count' => count($simNumbers),
                    'recipients' => $recipients,
                    'response' => $json ?? $response->body(),
                ];
            }

            if (in_array($code, [1006, 1007, 1031, 1032], true)) {
                $fallbackReason = self::ERROR_CODE_MAP[$code] ?? ('Code ' . $code);
                $simBatchRef = 'SIM-SMS-' . $code . '-' . strtoupper(substr(md5(implode(',', $liveNumbers) . microtime(true)), 0, 8));
                Log::info("[SmsService] BulkSMS BD One-to-Many returned {$code} ({$fallbackReason}); recorded simulated fallback {$simBatchRef}.");

                foreach ($liveNumbers as $digits) {
                    $this->recordLog(
                        $digits,
                        $eventKey,
                        $wireMessage,
                        'SENT',
                        $simBatchRef,
                        'BulkSMSBD (Simulated)',
                        $repairRequestId,
                        $deliveryJobId
                    );
                    $recipients[] = [
                        'to' => $digits,
                        'sent' => true,
                        'simulated' => true,
                        'provider_ref' => $simBatchRef,
                    ];
                }

                return [
                    'sent' => true,
                    'simulated' => true,
                    'code' => $code,
                    'provider_ref' => $simBatchRef,
                    'reason' => $fallbackReason,
                    'live_count' => 0,
                    'simulated_count' => count($uniquePhones),
                    'recipients' => $recipients,
                ];
            }

            $apiError = is_array($json) && !empty($json['error_message']) ? (string) $json['error_message'] : null;
            $errorDetail = $apiError ?? (self::ERROR_CODE_MAP[$code] ?? 'SMS gateway rejected request');

            foreach ($liveNumbers as $digits) {
                $this->recordLog(
                    $digits,
                    $eventKey,
                    $wireMessage,
                    'FAILED',
                    'ERR-' . $code,
                    'BulkSMSBD',
                    $repairRequestId,
                    $deliveryJobId
                );
                $recipients[] = [
                    'to' => $digits,
                    'sent' => false,
                    'simulated' => false,
                    'provider_ref' => 'ERR-' . $code,
                ];
            }

            return [
                'sent' => false,
                'simulated' => false,
                'code' => $code,
                'reason' => $errorDetail,
                'live_count' => 0,
                'simulated_count' => count($simNumbers),
                'recipients' => $recipients,
                'response' => $json ?? $response->body(),
            ];
        } catch (\Throwable $e) {
            Log::warning('[SmsService] Live One-to-Many SMS connection failed, falling back to simulated log: ' . $e->getMessage());
            $simBatchRef = 'SIM-SMS-OFFLINE-' . strtoupper(substr(md5(implode(',', $liveNumbers) . microtime(true)), 0, 8));

            foreach ($liveNumbers as $digits) {
                $this->recordLog(
                    $digits,
                    $eventKey,
                    $wireMessage,
                    'SENT',
                    $simBatchRef,
                    'BulkSMSBD (Simulated)',
                    $repairRequestId,
                    $deliveryJobId
                );
                $recipients[] = [
                    'to' => $digits,
                    'sent' => true,
                    'simulated' => true,
                    'provider_ref' => $simBatchRef,
                ];
            }

            return [
                'sent' => true,
                'simulated' => true,
                'code' => 202,
                'provider_ref' => $simBatchRef,
                'reason' => 'network_fallback_simulated',
                'live_count' => 0,
                'simulated_count' => count($uniquePhones),
                'recipients' => $recipients,
            ];
        }
    }

    /**
     * Many-to-Many personalized batch SMS dispatch via BulkSMS BD `/api/smsapimany`.
     *
     * @param  array<int, array{to?: string, message?: string}>  $items
     */
    public function sendManySms(
        array $items,
        string $eventKey = 'SMS_BATCH',
        ?int $repairRequestId = null,
        ?int $deliveryJobId = null,
        bool $forceSimulate = false
    ): array {
        $cleaned = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $digits = $this->normalizeBangladeshiPhone((string) ($item['to'] ?? ''));
            $wireMessage = $this->sanitizeMessage((string) ($item['message'] ?? ''));
            if ($digits === '' || $wireMessage === '') {
                continue;
            }
            $cleaned[] = [
                'to' => $digits,
                'message' => $wireMessage,
            ];
        }

        if ($cleaned === []) {
            return [
                'sent' => false,
                'simulated' => false,
                'reason' => 'missing_recipients',
                'live_count' => 0,
                'simulated_count' => 0,
                'recipients' => [],
            ];
        }

        $apiKey = (string) config('services.bulksms.api_key', '');
        $senderId = (string) config('services.bulksms.sender_id', '8809648908088');
        $simulateConfig = (bool) config('services.bulksms.simulate', false);
        $manyUrl = (string) config('services.bulksms.sms_many_url', self::DEFAULT_SMS_MANY_URL);

        $globalSimulate = $forceSimulate
            || $this->isTestingSimulationForced()
            || $simulateConfig
            || $this->isPlaceholderKey($apiKey);

        $simItems = [];
        $liveItems = [];
        foreach ($cleaned as $entry) {
            if ($globalSimulate || $this->isDemoOrPlaceholderPhone($entry['to'])) {
                $simItems[] = $entry;
            } else {
                $liveItems[] = $entry;
            }
        }

        $recipients = [];
        foreach ($simItems as $idx => $entry) {
            $simRef = 'SIM-SMS-' . strtoupper(substr(md5($entry['to'] . microtime(true) . $eventKey . $idx), 0, 10));
            $this->recordLog(
                $entry['to'],
                $eventKey,
                $entry['message'],
                'SENT',
                $simRef,
                'BulkSMSBD (Simulated)',
                $repairRequestId,
                $deliveryJobId
            );
            $recipients[] = [
                'to' => $entry['to'],
                'sent' => true,
                'simulated' => true,
                'provider_ref' => $simRef,
            ];
        }

        if ($liveItems === []) {
            return [
                'sent' => true,
                'simulated' => true,
                'code' => 202,
                'provider_ref' => $recipients[0]['provider_ref'] ?? null,
                'reason' => $this->isPlaceholderKey($apiKey) ? 'simulated_no_api_key' : 'simulated_sandbox_mode',
                'live_count' => 0,
                'simulated_count' => count($simItems),
                'recipients' => $recipients,
            ];
        }

        try {
            $response = Http::asForm()->timeout(10)->post($manyUrl, [
                'api_key' => $apiKey,
                'senderid' => $senderId,
                'messages' => json_encode($liveItems, JSON_UNESCAPED_UNICODE),
            ]);

            $json = $response->json();
            $code = $this->extractResponseCode($response, $json) ?? 1005;

            if ($code === 202) {
                $messageId = (string) ($json['message_id'] ?? ('bulksms_' . uniqid()));
                foreach ($liveItems as $entry) {
                    $this->recordLog(
                        $entry['to'],
                        $eventKey,
                        $entry['message'],
                        'SENT',
                        $messageId,
                        'BulkSMSBD',
                        $repairRequestId,
                        $deliveryJobId
                    );
                    $recipients[] = [
                        'to' => $entry['to'],
                        'sent' => true,
                        'simulated' => false,
                        'provider_ref' => $messageId,
                    ];
                }

                return [
                    'sent' => true,
                    'simulated' => false,
                    'code' => 202,
                    'provider_ref' => $messageId,
                    'live_count' => count($liveItems),
                    'simulated_count' => count($simItems),
                    'recipients' => $recipients,
                    'response' => $json ?? $response->body(),
                ];
            }

            if (in_array($code, [1006, 1007, 1031, 1032], true)) {
                $fallbackReason = self::ERROR_CODE_MAP[$code] ?? ('Code ' . $code);
                $simBatchRef = 'SIM-SMS-' . $code . '-' . strtoupper(substr(md5(json_encode($liveItems) . microtime(true)), 0, 8));
                Log::info("[SmsService] BulkSMS BD Many-to-Many returned {$code} ({$fallbackReason}); recorded simulated fallback {$simBatchRef}.");

                foreach ($liveItems as $entry) {
                    $this->recordLog(
                        $entry['to'],
                        $eventKey,
                        $entry['message'],
                        'SENT',
                        $simBatchRef,
                        'BulkSMSBD (Simulated)',
                        $repairRequestId,
                        $deliveryJobId
                    );
                    $recipients[] = [
                        'to' => $entry['to'],
                        'sent' => true,
                        'simulated' => true,
                        'provider_ref' => $simBatchRef,
                    ];
                }

                return [
                    'sent' => true,
                    'simulated' => true,
                    'code' => $code,
                    'provider_ref' => $simBatchRef,
                    'reason' => $fallbackReason,
                    'live_count' => 0,
                    'simulated_count' => count($cleaned),
                    'recipients' => $recipients,
                ];
            }

            $apiError = is_array($json) && !empty($json['error_message']) ? (string) $json['error_message'] : null;
            $errorDetail = $apiError ?? (self::ERROR_CODE_MAP[$code] ?? 'SMS gateway rejected request');

            foreach ($liveItems as $entry) {
                $this->recordLog(
                    $entry['to'],
                    $eventKey,
                    $entry['message'],
                    'FAILED',
                    'ERR-' . $code,
                    'BulkSMSBD',
                    $repairRequestId,
                    $deliveryJobId
                );
                $recipients[] = [
                    'to' => $entry['to'],
                    'sent' => false,
                    'simulated' => false,
                    'provider_ref' => 'ERR-' . $code,
                ];
            }

            return [
                'sent' => false,
                'simulated' => false,
                'code' => $code,
                'reason' => $errorDetail,
                'live_count' => 0,
                'simulated_count' => count($simItems),
                'recipients' => $recipients,
                'response' => $json ?? $response->body(),
            ];
        } catch (\Throwable $e) {
            Log::warning('[SmsService] Live Many-to-Many SMS connection failed, falling back to simulated log: ' . $e->getMessage());
            $simBatchRef = 'SIM-SMS-OFFLINE-' . strtoupper(substr(md5(json_encode($liveItems) . microtime(true)), 0, 8));

            foreach ($liveItems as $entry) {
                $this->recordLog(
                    $entry['to'],
                    $eventKey,
                    $entry['message'],
                    'SENT',
                    $simBatchRef,
                    'BulkSMSBD (Simulated)',
                    $repairRequestId,
                    $deliveryJobId
                );
                $recipients[] = [
                    'to' => $entry['to'],
                    'sent' => true,
                    'simulated' => true,
                    'provider_ref' => $simBatchRef,
                ];
            }

            return [
                'sent' => true,
                'simulated' => true,
                'code' => 202,
                'provider_ref' => $simBatchRef,
                'reason' => 'network_fallback_simulated',
                'live_count' => 0,
                'simulated_count' => count($cleaned),
                'recipients' => $recipients,
            ];
        }
    }

    public function sendVerificationOtpSms(string $toPhone, string $otp): array
    {
        $msg = "Your Meramot OTP is {$otp}. Valid for 10 minutes. Do not share this code.";
        return $this->sendSms($toPhone, $msg, 'AUTH_PHONE_OTP');
    }

    /**
     * Query BulkSMS BD account balance (`http://bulksmsbd.net/api/getBalanceApi`).
     */
    public function getCreditBalance(): array
    {
        $apiKey = (string) config('services.bulksms.api_key', '');
        $senderId = (string) config('services.bulksms.sender_id', '8809648908088');
        $simulateConfig = (bool) config('services.bulksms.simulate', false);
        $balanceUrl = (string) config('services.bulksms.balance_url', self::DEFAULT_BALANCE_URL);

        if ($this->isTestingSimulationForced() || $simulateConfig || $this->isPlaceholderKey($apiKey)) {
            return [
                'ok' => true,
                'simulated' => true,
                'code' => 202,
                'balance' => 'Sandbox Simulated Mode',
                'sender_id' => $senderId ?: '8809648908088',
                'note' => $this->isPlaceholderKey($apiKey)
                    ? 'Configure BULKSMS_API_KEY & BULKSMS_SENDER_ID for live telecom dispatch.'
                    : 'BULKSMS_SIMULATE=true — SMS logs are captured locally without consuming carrier credits.',
            ];
        }

        try {
            $response = Http::asForm()->timeout(5)->post($balanceUrl, [
                'api_key' => $apiKey,
            ]);

            $json = $response->json();
            $code = $this->extractResponseCode($response, $json);

            if (
                $response->successful()
                && is_array($json)
                && array_key_exists('balance', $json)
                && $json['balance'] !== null
                && $json['balance'] !== ''
                && ($code === 202 || $code === null)
            ) {
                return [
                    'ok' => true,
                    'simulated' => false,
                    'code' => $code ?? 202,
                    'balance' => 'BDT ' . $json['balance'],
                    'sender_id' => $senderId,
                    'note' => 'Connected to BulkSMS BD live gateway (demo numbers remain protected in sandbox mode).',
                ];
            }

            $apiError = is_array($json) && !empty($json['error_message']) ? (string) $json['error_message'] : null;
            $err = $apiError ?? ($code ? (self::ERROR_CODE_MAP[$code] ?? ('Code ' . $code)) : 'Gateway unreachable');
            return [
                'ok' => false,
                'simulated' => true,
                'code' => $code,
                'balance' => 'Simulated Fallback Active',
                'sender_id' => $senderId,
                'note' => "BulkSMS BD returned: {$err}. Auto-simulation active so alerts never fail.",
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'simulated' => true,
                'code' => null,
                'balance' => 'Simulated Fallback Active',
                'sender_id' => $senderId,
                'note' => 'Live gateway timeout — local SMS simulation fallback active.',
            ];
        }
    }

    private function recordLog(
        string $recipient,
        string $eventKey,
        string $message,
        string $status,
        ?string $providerRef,
        string $provider = 'BulkSMSBD',
        ?int $repairRequestId = null,
        ?int $deliveryJobId = null
    ): void {
        $safeStatus = in_array($status, ['QUEUED', 'SENT', 'FAILED'], true) ? $status : 'FAILED';

        try {
            if (!Schema::hasTable('notification_logs')) {
                return;
            }

            DB::transaction(function () use ($recipient, $eventKey, $message, $safeStatus, $providerRef, $provider, $repairRequestId, $deliveryJobId) {
                DB::table('notification_logs')->insert([
                    'repair_request_id' => $repairRequestId,
                    'delivery_job_id' => $deliveryJobId,
                    'channel' => 'SMS',
                    'recipient' => $recipient,
                    'subject' => $eventKey,
                    'body' => mb_substr($message, 0, 500),
                    'provider' => $provider,
                    'provider_ref' => $providerRef,
                    'status' => $safeStatus,
                    'sent_at' => $safeStatus === 'SENT' ? now() : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            Log::warning('[SmsService] Could not insert notification_logs row: ' . $e->getMessage());
        }
    }
}
