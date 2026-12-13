<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Library\SslCommerz\SslCommerzNotification;
use App\Models\FinancialLedger;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SslCommerzOfficialIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function official_sslcommerz_hosted_checkout_redirects_to_gateway_page_url()
    {
        $this->seed(DatabaseSeeder::class);

        config([
            'sslcommerz.apiCredentials.store_id' => 'meram69e94f4deeef1',
            'sslcommerz.apiCredentials.store_password' => 'meram69e94f4deeef1@ssl',
            'sslcommerz.force_live_in_tests' => true,
        ]);

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'sessionkey' => 'SBXSESSION9988',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/testede9988',
            ], 200),
        ]);

        $customer = User::where('email', 'customer@meramot.demo')->firstOrFail();
        $req = RepairRequest::where('customer_id', $customer->id)
            ->where('status', 'WAITING_APPROVAL')
            ->firstOrFail();

        $this->actingAs($customer)
            ->post("/requests/{$req->id}/respond-final-quote", ['decision' => 'approve'])
            ->assertStatus(302);

        $resp = $this->actingAs($customer)->post('/payment/initiate', [
            'repair_request_id' => $req->id,
            'payment_method' => 'SSLCOMMERZ',
        ]);

        $resp->assertRedirect('https://sandbox.sslcommerz.com/EasyCheckOut/testede9988');

        $txn = PaymentTransaction::where('repair_request_id', $req->id)->latest('id')->firstOrFail();
        $meta = json_decode((string) $txn->gateway_response, true);
        $this->assertEquals('sslcommerz_official_hosted', $meta['mode'] ?? null);
    }

    /** @test */
    public function official_pay_via_ajax_returns_easycheckout_json_payload()
    {
        $this->seed(DatabaseSeeder::class);

        config([
            'sslcommerz.apiCredentials.store_id' => 'meram69e94f4deeef1',
            'sslcommerz.apiCredentials.store_password' => 'meram69e94f4deeef1@ssl',
            'sslcommerz.force_live_in_tests' => true,
        ]);

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/ajax7766',
                'storeLogo' => 'https://sandbox.sslcommerz.com/logo.png',
            ], 200),
        ]);

        $customer = User::where('email', 'customer@meramot.demo')->firstOrFail();
        $req = RepairRequest::where('customer_id', $customer->id)
            ->where('status', 'WAITING_APPROVAL')
            ->firstOrFail();

        $this->actingAs($customer)
            ->post("/requests/{$req->id}/respond-final-quote", ['decision' => 'approve'])
            ->assertStatus(302);

        $resp = $this->actingAs($customer)->post('/payment/pay-via-ajax', [
            'cart_json' => json_encode([
                'repair_request_id' => $req->id,
                'payment_method' => 'BKASH',
            ]),
        ]);

        $resp->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => 'https://sandbox.sslcommerz.com/EasyCheckOut/ajax7766',
            ]);
    }

    /** @test */
    public function official_success_and_ipn_validate_transaction_and_reject_tampered_amount()
    {
        $this->seed(DatabaseSeeder::class);

        config([
            'sslcommerz.apiCredentials.store_id' => 'meram69e94f4deeef1',
            'sslcommerz.apiCredentials.store_password' => 'meram69e94f4deeef1@ssl',
            'sslcommerz.force_live_in_tests' => true,
        ]);

        $customer = User::where('email', 'customer@meramot.demo')->firstOrFail();
        $req = RepairRequest::where('customer_id', $customer->id)
            ->where('status', 'WAITING_APPROVAL')
            ->firstOrFail();

        $this->actingAs($customer)
            ->post("/requests/{$req->id}/respond-final-quote", ['decision' => 'approve'])
            ->assertStatus(302);

        $state = (object) ['tran_id' => '', 'amount' => '0.00'];

        Http::fake([
            'https://sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response([
                'status' => 'SUCCESS',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/val123',
            ], 200),
            'https://sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => function ($request) use ($state) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
                $isTamper = ($q['val_id'] ?? '') === 'VAL-TAMPER-01';
                return Http::response([
                    'status' => 'VALID',
                    'tran_id' => $state->tran_id,
                    'val_id' => $q['val_id'] ?? '',
                    'bank_tran_id' => 'BNK-OFFICIAL-999',
                    'card_type' => 'BKASH-BKash',
                    'card_issuer' => 'BKash Mobile Banking',
                    'amount' => $isTamper ? '1.00' : $state->amount,
                    'store_amount' => $isTamper ? '0.98' : $state->amount,
                    'currency_type' => 'BDT',
                    'currency_amount' => $isTamper ? '1.00' : $state->amount,
                    'tran_date' => '2026-12-14 04:55:00',
                ], 200);
            },
        ]);

        $this->actingAs($customer)->post('/payment/initiate', [
            'repair_request_id' => $req->id,
            'payment_method' => 'CARD',
        ])->assertStatus(302);

        $txn = PaymentTransaction::where('repair_request_id', $req->id)->latest('id')->firstOrFail();
        $state->tran_id = $txn->transaction_reference;
        $state->amount = number_format((float) $txn->amount, 2, '.', '');

        // 1. Tampered validation amount must be rejected
        $this->postJson('/payment/ipn', [
            'tran_id' => $txn->transaction_reference,
            'val_id' => 'VAL-TAMPER-01',
            'status' => 'VALID',
        ])->assertStatus(422);

        $this->assertEquals('FAILED', $txn->fresh()->status);

        // 2. Valid amount matching transaction succeeds & settles once
        $this->actingAs($customer)->post('/payment/success', [
            'tran_id' => $txn->transaction_reference,
            'val_id' => 'VAL-OFFICIAL-999',
            'status' => 'VALID',
        ])->assertRedirect(route('invoices.show', ['invoice' => $txn->invoice_id, 'paid' => 1]));

        $this->assertEquals('PAID', $txn->fresh()->status);
        $this->assertEquals(1, FinancialLedger::where('payment_id', $txn->id)->where('entry_type', 'CUSTOMER_PAYMENT')->count());
    }

    /** @test */
    public function csrf_middleware_exempts_official_sslcommerz_callback_routes()
    {
        $ref = new \ReflectionClass(VerifyCsrfToken::class);
        $prop = $ref->getProperty('except');
        $prop->setAccessible(true);
        $except = $prop->getValue(app(VerifyCsrfToken::class));

        foreach (['/payment/success', '/payment/fail', '/payment/cancel', '/payment/ipn', '/payment/pay-via-ajax'] as $uri) {
            $this->assertContains($uri, $except);
        }
    }
}
