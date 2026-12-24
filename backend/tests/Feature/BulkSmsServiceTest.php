<?php

namespace Tests\Feature;

use App\Services\SmsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BulkSmsServiceTest extends TestCase
{
    use RefreshDatabase;

    private function enableLiveBulkSmsMocking(): void
    {
        config([
            'services.bulksms.allow_in_testing' => true,
            'services.bulksms.api_key' => 'fake_live_key_999',
            'services.bulksms.sender_id' => '8809648908088',
            'services.bulksms.simulate' => false,
            'services.bulksms.sms_url' => 'http://bulksmsbd.net/api/smsapi',
            'services.bulksms.sms_many_url' => 'http://bulksmsbd.net/api/smsapimany',
            'services.bulksms.balance_url' => 'http://bulksmsbd.net/api/getBalanceApi',
        ]);
    }

    /** @test */
    public function send_sms_posts_form_payload_sanitizes_single_quotes_and_logs_delivery(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fake([
            'http://bulksmsbd.net/api/smsapi' => Http::response([
                'response_code' => 202,
                'message_id' => 'BULK_MSG_101',
                'success_message' => 'SMS Submitted Successfully',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendSms('01712345678', " Customer's device is ready ", 'REPAIR_READY');

        $this->assertTrue($result['sent']);
        $this->assertFalse($result['simulated']);
        $this->assertSame(202, $result['code']);
        $this->assertSame('BULK_MSG_101', $result['provider_ref']);

        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->method() === 'POST'
                && $request->url() === 'http://bulksmsbd.net/api/smsapi'
                && ($data['api_key'] ?? null) === 'fake_live_key_999'
                && ($data['type'] ?? null) === 'text'
                && ($data['senderid'] ?? null) === '8809648908088'
                && ($data['number'] ?? null) === '8801712345678'
                && ($data['message'] ?? null) === 'Customers device is ready';
        });

        $log = DB::table('notification_logs')
            ->where('channel', 'SMS')
            ->where('recipient', '8801712345678')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame('SENT', $log->status);
        $this->assertSame('BulkSMSBD', $log->provider);
        $this->assertSame('BULK_MSG_101', $log->provider_ref);
        $this->assertSame('Customers device is ready', $log->body);
    }

    /** @test */
    public function send_verification_otp_sms_uses_compliant_bulksms_template(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fake([
            'http://bulksmsbd.net/api/smsapi' => Http::response([
                'response_code' => 202,
                'message_id' => 'OTP_MSG_202',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendVerificationOtpSms('01812345678', '654321');

        $this->assertTrue($result['sent']);
        $this->assertFalse($result['simulated']);

        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->method() === 'POST'
                && ($data['number'] ?? null) === '8801812345678'
                && str_starts_with((string) ($data['message'] ?? ''), 'Your Meramot OTP is 654321.');
        });
    }

    /** @test */
    public function send_bulk_sms_batches_live_numbers_and_simulates_demo_numbers_locally(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fake([
            'http://bulksmsbd.net/api/smsapi' => Http::response([
                'response_code' => 202,
                'message_id' => 'BATCH_777',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendBulkSms(
            ['01712345678', '01700001111', '8801912345678', '01712345678'],
            "Workshop's queue updated"
        );

        $this->assertTrue($result['sent']);
        $this->assertFalse($result['simulated']);
        $this->assertSame(202, $result['code']);
        $this->assertSame(2, $result['live_count']);
        $this->assertSame(1, $result['simulated_count']);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->method() === 'POST'
                && $request->url() === 'http://bulksmsbd.net/api/smsapi'
                && ($data['number'] ?? null) === '8801712345678,8801912345678'
                && ($data['message'] ?? null) === 'Workshops queue updated';
        });

        $this->assertSame(3, DB::table('notification_logs')->where('channel', 'SMS')->count());
        $this->assertSame(
            'BulkSMSBD (Simulated)',
            DB::table('notification_logs')->where('recipient', '8801700001111')->value('provider')
        );
    }

    /** @test */
    public function send_many_sms_posts_json_messages_payload_to_smsapimany(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fake([
            'http://bulksmsbd.net/api/smsapimany' => Http::response([
                'response_code' => 202,
                'message_id' => 'MANY_888',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendManySms([
            ['to' => '01712345678', 'message' => 'Hello 1'],
            ['to' => '01812345678', 'message' => 'Hello 2'],
        ]);

        $this->assertTrue($result['sent']);
        $this->assertFalse($result['simulated']);
        $this->assertSame(202, $result['code']);
        $this->assertSame(2, $result['live_count']);

        Http::assertSent(function ($request) {
            $data = $request->data();
            $decoded = json_decode((string) ($data['messages'] ?? ''), true);
            return $request->method() === 'POST'
                && $request->url() === 'http://bulksmsbd.net/api/smsapimany'
                && ($data['api_key'] ?? null) === 'fake_live_key_999'
                && ($data['senderid'] ?? null) === '8809648908088'
                && $decoded === [
                    ['to' => '8801712345678', 'message' => 'Hello 1'],
                    ['to' => '8801812345678', 'message' => 'Hello 2'],
                ];
        });
    }

    /** @test */
    public function get_credit_balance_posts_and_handles_success_and_error_responses(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fakeSequence('http://bulksmsbd.net/api/getBalanceApi')
            ->push(['response_code' => 202, 'balance' => '250.75'], 200)
            ->push(['response_code' => 1011, 'error_message' => 'User Id not found'], 200);

        $service = app(SmsService::class);

        $okResult = $service->getCreditBalance();
        $this->assertTrue($okResult['ok']);
        $this->assertFalse($okResult['simulated']);
        $this->assertSame(202, $okResult['code']);
        $this->assertSame('BDT 250.75', $okResult['balance']);

        $errResult = $service->getCreditBalance();
        $this->assertFalse($errResult['ok']);
        $this->assertTrue($errResult['simulated']);
        $this->assertSame(1011, $errResult['code']);
        $this->assertStringContainsString('User Id not found', $errResult['note']);

        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->method() === 'POST'
                && $request->url() === 'http://bulksmsbd.net/api/getBalanceApi'
                && ($data['api_key'] ?? null) === 'fake_live_key_999';
        });
    }

    /** @test */
    public function error_codes_handle_graceful_fallback_rejection_and_html_error_pages(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fakeSequence('http://bulksmsbd.net/api/smsapi')
            ->push(['response_code' => 1007], 200)
            ->push(['response_code' => 1032], 200)
            ->push(['response_code' => 1011, 'error_message' => 'User Id not found'], 200)
            ->push('<html><body>502 Bad Gateway</body></html>', 200, ['Content-Type' => 'text/html']);

        $service = app(SmsService::class);

        $insufficient = $service->sendSms('01712345678', 'Test 1007');
        $this->assertTrue($insufficient['sent']);
        $this->assertTrue($insufficient['simulated']);
        $this->assertSame(1007, $insufficient['code']);

        $ipBlocked = $service->sendSms('01712345678', 'Test 1032');
        $this->assertTrue($ipBlocked['sent']);
        $this->assertTrue($ipBlocked['simulated']);
        $this->assertSame(1032, $ipBlocked['code']);

        $invalidUser = $service->sendSms('01712345678', 'Test 1011');
        $this->assertFalse($invalidUser['sent']);
        $this->assertFalse($invalidUser['simulated']);
        $this->assertSame(1011, $invalidUser['code']);
        $this->assertSame('User Id not found', $invalidUser['reason']);

        $htmlPage = $service->sendSms('01712345678', 'Test HTML 200');
        $this->assertFalse($htmlPage['sent']);
        $this->assertFalse($htmlPage['simulated']);
        $this->assertSame(1005, $htmlPage['code']);

        $this->assertSame(
            2,
            DB::table('notification_logs')->where('channel', 'SMS')->where('status', 'FAILED')->count()
        );
    }

    /** @test */
    public function strict_live_mode_fails_loudly_on_1032_ip_not_whitelisted(): void
    {
        $this->enableLiveBulkSmsMocking();

        Http::fake([
            'http://bulksmsbd.net/api/smsapi' => Http::response([
                'response_code' => 1032,
                'error_message' => 'IP Not whitelisted',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendSms('01751577562', 'Strict live OTP test', 'BKASH_PAYMENT_OTP', null, null, false, true);

        $this->assertFalse($result['sent']);
        $this->assertFalse($result['simulated']);
        $this->assertSame(1032, $result['code']);
        $this->assertStringContainsString('IP Not whitelisted', $result['reason']);

        $this->assertDatabaseHas('notification_logs', [
            'channel' => 'SMS',
            'recipient' => '8801751577562',
            'subject' => 'BKASH_PAYMENT_OTP',
            'status' => 'FAILED',
            'provider_ref' => 'ERR-1032',
        ]);
    }
}
