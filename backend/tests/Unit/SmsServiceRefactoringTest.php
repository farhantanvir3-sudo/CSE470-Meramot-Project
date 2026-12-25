<?php

namespace Tests\Unit;

use App\Services\SmsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SmsServiceRefactoringTest extends TestCase
{
    use RefreshDatabase;

    private function configureLiveFakeGateway(): void
    {
        config([
            'services.bulksms.allow_in_testing' => true,
            'services.bulksms.api_key' => 'unit_live_key_12345',
            'services.bulksms.sender_id' => '8809648908088',
            'services.bulksms.simulate' => false,
            'services.bulksms.sms_url' => 'http://bulksmsbd.net/api/smsapi',
            'services.bulksms.sms_many_url' => 'http://bulksmsbd.net/api/smsapimany',
        ]);
    }

    public function test_send_bulk_sms_and_send_many_sms_reject_empty_inputs(): void
    {
        $service = app(SmsService::class);

        $bulkEmpty = $service->sendBulkSms(['', '---'], 'Hello');
        $this->assertFalse($bulkEmpty['sent']);
        $this->assertSame('missing_phone', $bulkEmpty['reason']);
        $this->assertSame(0, $bulkEmpty['live_count']);

        $manyEmpty = $service->sendManySms([['to' => '', 'message' => 'Test'], 'not-an-array']);
        $this->assertFalse($manyEmpty['sent']);
        $this->assertSame('missing_recipients', $manyEmpty['reason']);
        $this->assertSame(0, $manyEmpty['live_count']);
    }

    public function test_send_bulk_sms_dispatches_batched_payload_sanitizes_quotes_and_splits_demo_numbers(): void
    {
        $this->configureLiveFakeGateway();

        Http::fake([
            'http://bulksmsbd.net/api/smsapi' => Http::response([
                'response_code' => 202,
                'message_id' => 'UNIT_BULK_202',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendBulkSms(
            ['01712345678', '01700009999', '8801812345678', '01712345678'],
            "Customer's repair update"
        );

        $this->assertTrue($result['sent']);
        $this->assertFalse($result['simulated']);
        $this->assertSame(202, $result['code']);
        $this->assertSame('UNIT_BULK_202', $result['provider_ref']);
        $this->assertSame(2, $result['live_count']);
        $this->assertSame(1, $result['simulated_count']);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $data = $request->data();
            return $request->url() === 'http://bulksmsbd.net/api/smsapi'
                && ($data['type'] ?? null) === 'text'
                && ($data['number'] ?? null) === '8801712345678,8801812345678'
                && ($data['message'] ?? null) === 'Customers repair update';
        });

        $this->assertSame(3, DB::table('notification_logs')->where('channel', 'SMS')->count());
    }

    public function test_send_many_sms_dispatches_personalized_json_messages_through_shared_dispatcher(): void
    {
        $this->configureLiveFakeGateway();

        Http::fake([
            'http://bulksmsbd.net/api/smsapimany' => Http::response([
                'response_code' => 202,
                'message_id' => 'UNIT_MANY_202',
            ], 200),
        ]);

        $service = app(SmsService::class);
        $result = $service->sendManySms([
            ['to' => '01912345678', 'message' => "Ali's phone ready"],
            ['to' => '01800001234', 'message' => 'Demo skip'],
        ], 'JOB_READY');

        $this->assertTrue($result['sent']);
        $this->assertFalse($result['simulated']);
        $this->assertSame(202, $result['code']);
        $this->assertSame(1, $result['live_count']);
        $this->assertSame(1, $result['simulated_count']);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $data = $request->data();
            $messages = json_decode((string) ($data['messages'] ?? '[]'), true);
            return $request->url() === 'http://bulksmsbd.net/api/smsapimany'
                && is_array($messages)
                && count($messages) === 1
                && ($messages[0]['to'] ?? null) === '8801912345678'
                && ($messages[0]['message'] ?? null) === 'Alis phone ready';
        });
    }

    public function test_shared_bulk_dispatcher_handles_fallback_codes_hard_rejections_and_network_errors(): void
    {
        $this->configureLiveFakeGateway();
        $service = app(SmsService::class);

        // 1. Soft fallback code (1032 IP not whitelisted) -> simulated SENT fallback
        Http::fake([
            'http://bulksmsbd.net/api/smsapi' => Http::response(['response_code' => 1032], 200),
        ]);
        $fallbackRes = $service->sendBulkSms(['01712345678'], 'Alert');
        $this->assertTrue($fallbackRes['sent']);
        $this->assertTrue($fallbackRes['simulated']);
        $this->assertSame(1032, $fallbackRes['code']);
        $this->assertSame('IP Not whitelisted', $fallbackRes['reason']);

        // 2. Hard rejection code (1002 sender id disabled) -> sent=false + FAILED log
        Http::fake([
            'http://bulksmsbd.net/api/smsapimany' => Http::response(['response_code' => 1002], 200),
        ]);
        $hardFailRes = $service->sendManySms([['to' => '01755556666', 'message' => 'Test']]);
        $this->assertFalse($hardFailRes['sent']);
        $this->assertFalse($hardFailRes['simulated']);
        $this->assertSame(1002, $hardFailRes['code']);
        $this->assertDatabaseHas('notification_logs', [
            'recipient' => '8801755556666',
            'status' => 'FAILED',
            'provider_ref' => 'ERR-1002',
        ]);
    }

    public function test_shared_bulk_dispatcher_falls_back_gracefully_on_network_exception(): void
    {
        $this->configureLiveFakeGateway();
        $service = app(SmsService::class);

        Http::fake(function () {
            throw new ConnectionException('Gateway unreachable');
        });

        $offlineRes = $service->sendBulkSms(['01766667777'], 'Offline fallback check');
        $this->assertTrue($offlineRes['sent']);
        $this->assertTrue($offlineRes['simulated']);
        $this->assertSame('network_fallback_simulated', $offlineRes['reason']);
    }
}
