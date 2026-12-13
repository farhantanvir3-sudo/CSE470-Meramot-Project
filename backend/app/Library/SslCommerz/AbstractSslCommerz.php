<?php

namespace App\Library\SslCommerz;

use Illuminate\Support\Facades\Http;

abstract class AbstractSslCommerz implements SslCommerzInterface
{
    protected $apiUrl;
    protected $storeId;
    protected $storePassword;
    protected $sslc_data = null;

    protected function setStoreId($storeID)
    {
        $this->storeId = $storeID;
    }

    protected function getStoreId()
    {
        return $this->storeId;
    }

    protected function setStorePassword($storePassword)
    {
        $this->storePassword = $storePassword;
    }

    protected function getStorePassword()
    {
        return $this->storePassword;
    }

    protected function setApiUrl($url)
    {
        $this->apiUrl = $url;
    }

    protected function getApiUrl()
    {
        return $this->apiUrl;
    }

    /**
     * Post payload to SSLCommerz v4 API using Laravel's HTTP client
     * (compatible with Http::fake() in tests and fast connect timeouts in production).
     *
     * @param array|mixed $data
     * @param array $header
     * @param bool $setLocalhost
     * @return string
     */
    public function callToApi($data, $header = [], $setLocalhost = false)
    {
        try {
            $pending = Http::asForm()
                ->connectTimeout(12)
                ->timeout(20);

            if (!empty($header)) {
                $pending = $pending->withHeaders($header);
            }

            if ($setLocalhost) {
                $pending = $pending->withoutVerifying();
            }

            $response = $pending->post($this->getApiUrl(), is_array($data) ? $data : []);

            if ($response->successful()) {
                return $response->body();
            }

            return 'FAILED TO CONNECT WITH SSLCOMMERZ API';
        } catch (\Throwable $e) {
            return 'FAILED TO CONNECT WITH SSLCOMMERZ API';
        }
    }

    /**
     * Format SSLCommerz response for Hosted Redirect vs EasyCheckout AJAX popup.
     *
     * @param string|false $response
     * @param string $type
     * @param string $pattern
     * @return array|false|mixed|string
     */
    public function formatResponse($response, $type = 'checkout', $pattern = 'json')
    {
        $sslcz = is_string($response) ? json_decode($response, true) : null;
        if (!is_array($sslcz)) {
            $sslcz = [];
        }

        if ($type !== 'checkout') {
            return $sslcz;
        }

        if (!empty($sslcz['GatewayPageURL'])) {
            $statusKey = (!empty($this->getApiUrl()) && str_starts_with($this->getApiUrl(), 'https://securepay.sslcommerz.com'))
                ? 'SUCCESS'
                : 'success';

            $payload = json_encode([
                'status' => $statusKey,
                'data' => $sslcz['GatewayPageURL'],
                'logo' => $sslcz['storeLogo'] ?? '',
            ]);
        } else {
            $failedReason = (string) ($sslcz['failedreason'] ?? 'Unable to initialize SSLCommerz payment session.');
            if (strpos($failedReason, 'Store Credential') === false) {
                $message = $failedReason;
            } else {
                $message = 'Check the SSLCZ_TESTMODE and SSLCZ_STORE_PASSWORD value in your .env; DO NOT USE MERCHANT PANEL PASSWORD HERE.';
            }
            $payload = json_encode(['status' => 'fail', 'data' => null, 'message' => $message]);
        }

        if ($pattern === 'json') {
            return $payload;
        }

        echo $payload;
        return $payload;
    }

    /**
     * Redirect helper preserved from official SslCommerz interface.
     */
    public function redirect($url, $permanent = false)
    {
        header('Location: ' . $url, true, $permanent ? 301 : 302);
        exit();
    }
}
