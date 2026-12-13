<?php

// Official SSLCommerz-Laravel Configuration (adapted cleanly for Meramot)

$isTestMode = filter_var(
    env('SSLCZ_TESTMODE', env('SSLCOMMERZ_IS_SANDBOX', true)),
    FILTER_VALIDATE_BOOLEAN
);

$apiDomain = $isTestMode
    ? 'https://sandbox.sslcommerz.com'
    : 'https://securepay.sslcommerz.com';

return [
    'testmode' => $isTestMode,
    'apiCredentials' => [
        'store_id' => env('SSLCZ_STORE_ID', env('SSLCOMMERZ_STORE_ID')),
        'store_password' => env('SSLCZ_STORE_PASSWORD', env('SSLCOMMERZ_STORE_PASSWORD')),
    ],
    'apiUrl' => [
        'make_payment' => '/gwprocess/v4/api.php',
        'transaction_status' => '/validator/api/merchantTransIDvalidationAPI.php',
        'order_validate' => '/validator/api/validationserverAPI.php',
        'refund_payment' => '/validator/api/merchantTransIDvalidationAPI.php',
        'refund_status' => '/validator/api/merchantTransIDvalidationAPI.php',
    ],
    'apiDomain' => $apiDomain,
    'connect_from_localhost' => filter_var(env('IS_LOCALHOST', false), FILTER_VALIDATE_BOOLEAN),
    'force_live_in_tests' => false,
    'success_url' => '/payment/success',
    'failed_url' => '/payment/fail',
    'cancel_url' => '/payment/cancel',
    'ipn_url' => '/payment/ipn',
];
