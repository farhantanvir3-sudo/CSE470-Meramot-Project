<?php

namespace App\Library\SslCommerz;

use Illuminate\Support\Facades\Http;

class SslCommerzNotification extends AbstractSslCommerz
{
    protected $data = [];
    protected $config = [];

    private $successUrl;
    private $cancelUrl;
    private $failedUrl;
    private $ipnUrl;
    private $error;

    public function __construct()
    {
        $this->config = config('sslcommerz', []);

        $this->setStoreId($this->config['apiCredentials']['store_id'] ?? '');
        $this->setStorePassword($this->config['apiCredentials']['store_password'] ?? '');
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getSslcData()
    {
        return $this->sslc_data;
    }

    public function orderValidate($post_data, $trx_id = '', $amount = 0, $currency = 'BDT')
    {
        if (empty($post_data) || $trx_id === '' || !is_array($post_data)) {
            $this->error = 'Please provide valid transaction ID and post request data';
            return false;
        }

        return $this->validate($trx_id, $amount, $currency, $post_data);
    }

    /**
     * Validate SSLCommerz callback/IPN payload via Official Validation Server API + Hash Check.
     */
    protected function validate($merchant_trans_id, $merchant_trans_amount, $merchant_trans_currency, $post_data)
    {
        if (empty($merchant_trans_id) || empty($merchant_trans_amount) || empty($post_data['val_id'])) {
            $this->error = 'Invalid data';
            return false;
        }

        $val_id = urlencode((string) $post_data['val_id']);
        $store_id = urlencode((string) $this->getStoreId());
        $store_passwd = urlencode((string) $this->getStorePassword());
        $requested_url = rtrim((string) $this->config['apiDomain'], '/')
            . $this->config['apiUrl']['order_validate']
            . "?val_id={$val_id}&store_id={$store_id}&store_passwd={$store_passwd}&v=1&format=json";

        try {
            $pending = Http::connectTimeout(12)->timeout(20);
            if (!empty($this->config['connect_from_localhost'])) {
                $pending = $pending->withoutVerifying();
            }
            $httpResp = $pending->get($requested_url);
            if (!$httpResp->successful()) {
                $this->error = 'Failed to connect with SSLCOMMERZ';
                return false;
            }
            $result = json_decode($httpResp->body());
        } catch (\Throwable $e) {
            $this->error = 'Failed to connect with SSLCOMMERZ';
            return false;
        }

        if (!$result || empty($result->status)) {
            $this->error = 'Invalid response from SSLCOMMERZ validation API';
            return false;
        }

        $this->sslc_data = $result;
        $status = (string) ($result->status ?? '');
        $tran_id = (string) ($result->tran_id ?? '');
        $amount = (float) ($result->amount ?? 0);
        $currency_type = (string) ($result->currency_type ?? 'BDT');
        $currency_amount = (float) ($result->currency_amount ?? 0);

        if ($status === 'VALID' || $status === 'VALIDATED') {
            if (strtoupper((string) $merchant_trans_currency) === 'BDT') {
                if (trim((string) $merchant_trans_id) === trim($tran_id) && abs((float) $merchant_trans_amount - $amount) < 1) {
                    return true;
                }
                $this->error = 'Data has been tampered';
                return false;
            }

            if (
                trim((string) $merchant_trans_id) === trim($tran_id)
                && abs((float) $merchant_trans_amount - $currency_amount) < 1
                && trim((string) $merchant_trans_currency) === trim($currency_type)
            ) {
                return true;
            }

            $this->error = 'Data has been tampered';
            return false;
        }

        $this->error = 'Failed Transaction';
        return false;
    }

    /**
     * Verify SSLCommerz callback MD5 signature (when verify_sign & verify_key are provided).
     */
    public function SSLCOMMERZ_hash_verify($post_data, $store_passwd = '')
    {
        if (isset($post_data['verify_sign'], $post_data['verify_key'])) {
            $pre_define_key = explode(',', (string) $post_data['verify_key']);
            $new_data = [];
            foreach ($pre_define_key as $value) {
                $k = trim($value);
                if ($k !== '' && array_key_exists($k, $post_data)) {
                    $new_data[$k] = $post_data[$k];
                }
            }
            $new_data['store_passwd'] = md5((string) $store_passwd);
            ksort($new_data);

            $hash_string = '';
            foreach ($new_data as $key => $value) {
                $hash_string .= $key . '=' . $value . '&';
            }
            $hash_string = rtrim($hash_string, '&');

            if (md5($hash_string) === $post_data['verify_sign']) {
                return true;
            }

            $this->error = 'Verification signature not matched';
            return false;
        }

        $this->error = 'Required data missing. ex: verify_key, verify_sign';
        return false;
    }

    /**
     * Initiate SSLCommerz Hosted Redirect or EasyCheckout AJAX popup session.
     *
     * @param array $requestData
     * @param string $type 'checkout' | 'hosted'
     * @param string $pattern 'json' | 'array'
     * @return array|string
     */
    public function makePayment(array $requestData, $type = 'checkout', $pattern = 'json')
    {
        if (empty($requestData)) {
            $msg = 'Please provide a valid information list about transaction with transaction id, amount, success url, fail url, cancel url, store id and pass at least';
            return $type === 'hosted'
                ? ['status' => 'FAIL', 'failedreason' => $msg]
                : json_encode(['status' => 'fail', 'data' => null, 'message' => $msg]);
        }

        $this->setApiUrl(rtrim((string) $this->config['apiDomain'], '/') . $this->config['apiUrl']['make_payment']);
        $this->setParams($requestData);
        $this->setAuthenticationInfo();

        $response = $this->callToApi($this->data, [], !empty($this->config['connect_from_localhost']));

        if ($type === 'hosted') {
            $formatted = $this->formatResponse($response, 'hosted');
            if (!is_array($formatted) || empty($formatted)) {
                return [
                    'status' => 'FAIL',
                    'failedreason' => is_string($response) ? $response : 'Failed to connect with SSLCommerz gateway.',
                ];
            }
            return $formatted;
        }

        return $this->formatResponse($response, $type, $pattern);
    }

    protected function resolveBaseUrl(): string
    {
        $configured = rtrim((string) config('app.url', ''), '/');
        if ($configured !== '') {
            return $configured;
        }
        return rtrim(url('/'), '/');
    }

    protected function setSuccessUrl()
    {
        $this->successUrl = $this->resolveBaseUrl() . ($this->config['success_url'] ?? '/payment/success');
    }

    protected function getSuccessUrl()
    {
        return $this->successUrl;
    }

    protected function setFailedUrl()
    {
        $this->failedUrl = $this->resolveBaseUrl() . ($this->config['failed_url'] ?? '/payment/fail');
    }

    protected function getFailedUrl()
    {
        return $this->failedUrl;
    }

    protected function setCancelUrl()
    {
        $this->cancelUrl = $this->resolveBaseUrl() . ($this->config['cancel_url'] ?? '/payment/cancel');
    }

    protected function getCancelUrl()
    {
        return $this->cancelUrl;
    }

    protected function setIPNUrl()
    {
        $this->ipnUrl = $this->resolveBaseUrl() . ($this->config['ipn_url'] ?? '/payment/ipn');
    }

    protected function getIPNUrl()
    {
        return $this->ipnUrl;
    }

    public function setParams($requestData)
    {
        $this->setRequiredInfo($requestData);
        $this->setCustomerInfo($requestData);
        $this->setShipmentInfo($requestData);
        $this->setProductInfo($requestData);
        $this->setAdditionalInfo($requestData);
    }

    public function setAuthenticationInfo()
    {
        $this->data['store_id'] = $this->getStoreId();
        $this->data['store_passwd'] = $this->getStorePassword();

        return $this->data;
    }

    public function setRequiredInfo(array $info)
    {
        $this->data['total_amount'] = $info['total_amount'];
        $this->data['currency'] = $info['currency'];
        $this->data['tran_id'] = $info['tran_id'];
        $this->data['product_category'] = $info['product_category'];

        $this->setSuccessUrl();
        $this->setFailedUrl();
        $this->setCancelUrl();
        $this->setIPNUrl();

        $this->data['success_url'] = $this->getSuccessUrl();
        $this->data['fail_url'] = $this->getFailedUrl();
        $this->data['cancel_url'] = $this->getCancelUrl();
        $this->data['ipn_url'] = $this->getIPNUrl();

        $this->data['multi_card_name'] = $info['multi_card_name'] ?? null;
        $this->data['allowed_bin'] = $info['allowed_bin'] ?? null;
        $this->data['emi_option'] = $info['emi_option'] ?? null;
        $this->data['emi_max_inst_option'] = $info['emi_max_inst_option'] ?? null;
        $this->data['emi_selected_inst'] = $info['emi_selected_inst'] ?? null;
        $this->data['emi_allow_only'] = $info['emi_allow_only'] ?? 0;

        return $this->data;
    }

    public function setCustomerInfo(array $info)
    {
        $this->data['cus_name'] = $info['cus_name'] ?? null;
        $this->data['cus_email'] = $info['cus_email'] ?? null;
        $this->data['cus_add1'] = $info['cus_add1'] ?? null;
        $this->data['cus_add2'] = $info['cus_add2'] ?? null;
        $this->data['cus_city'] = $info['cus_city'] ?? null;
        $this->data['cus_state'] = $info['cus_state'] ?? null;
        $this->data['cus_postcode'] = $info['cus_postcode'] ?? null;
        $this->data['cus_country'] = $info['cus_country'] ?? null;
        $this->data['cus_phone'] = $info['cus_phone'] ?? null;
        $this->data['cus_fax'] = $info['cus_fax'] ?? null;

        return $this->data;
    }

    public function setShipmentInfo(array $info)
    {
        $this->data['shipping_method'] = $info['shipping_method'] ?? null;
        $this->data['num_of_item'] = $info['num_of_item'] ?? 1;
        $this->data['ship_name'] = $info['ship_name'] ?? null;
        $this->data['ship_add1'] = $info['ship_add1'] ?? null;
        $this->data['ship_add2'] = $info['ship_add2'] ?? null;
        $this->data['ship_city'] = $info['ship_city'] ?? null;
        $this->data['ship_state'] = $info['ship_state'] ?? null;
        $this->data['ship_postcode'] = $info['ship_postcode'] ?? null;
        $this->data['ship_country'] = $info['ship_country'] ?? null;

        return $this->data;
    }

    public function setProductInfo(array $info)
    {
        $this->data['product_name'] = $info['product_name'] ?? '';
        $this->data['product_category'] = $info['product_category'] ?? '';
        $this->data['product_profile'] = $info['product_profile'] ?? '';

        $this->data['hours_till_departure'] = $info['hours_till_departure'] ?? null;
        $this->data['flight_type'] = $info['flight_type'] ?? null;
        $this->data['pnr'] = $info['pnr'] ?? null;
        $this->data['journey_from_to'] = $info['journey_from_to'] ?? null;
        $this->data['third_party_booking'] = $info['third_party_booking'] ?? null;
        $this->data['hotel_name'] = $info['hotel_name'] ?? null;
        $this->data['length_of_stay'] = $info['length_of_stay'] ?? null;
        $this->data['check_in_time'] = $info['check_in_time'] ?? null;
        $this->data['hotel_city'] = $info['hotel_city'] ?? null;
        $this->data['product_type'] = $info['product_type'] ?? null;
        $this->data['topup_number'] = $info['topup_number'] ?? null;
        $this->data['country_topup'] = $info['country_topup'] ?? null;
        $this->data['cart'] = $info['cart'] ?? null;
        $this->data['product_amount'] = $info['product_amount'] ?? null;
        $this->data['vat'] = $info['vat'] ?? null;
        $this->data['discount_amount'] = $info['discount_amount'] ?? null;
        $this->data['convenience_fee'] = $info['convenience_fee'] ?? null;

        return $this->data;
    }

    public function setAdditionalInfo(array $info)
    {
        $this->data['value_a'] = $info['value_a'] ?? null;
        $this->data['value_b'] = $info['value_b'] ?? null;
        $this->data['value_c'] = $info['value_c'] ?? null;
        $this->data['value_d'] = $info['value_d'] ?? null;

        return $this->data;
    }
}
