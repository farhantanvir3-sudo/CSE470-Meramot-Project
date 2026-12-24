<?php

return [
    'gmail' => [
        'enabled' => env('ENABLE_EMAIL_NOTIFICATIONS', true),
        'user' => env('GMAIL_USER', 'meramotbd.official@gmail.com'),
        'from' => env('GMAIL_FROM', 'Meramot Official <meramotbd.official@gmail.com>'),
        'client_id' => env('GMAIL_CLIENT_ID', ''),
        'client_secret' => env('GMAIL_CLIENT_SECRET', ''),
        'refresh_token' => env('GMAIL_REFRESH_TOKEN', ''),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID', env('GMAIL_CLIENT_ID', '')),
        'client_secret' => env('GOOGLE_CLIENT_SECRET', env('GMAIL_CLIENT_SECRET', '')),
        'redirect' => env('GOOGLE_REDIRECT_URI', ''),
    ],

    'bulksms' => [
        'api_key' => env('BULKSMS_API_KEY', ''),
        'sender_id' => env('BULKSMS_SENDER_ID', '8809648908088'),
        'simulate' => filter_var(env('BULKSMS_SIMULATE', false), FILTER_VALIDATE_BOOLEAN),
        'sms_url' => env('BULKSMS_API_URL', 'http://bulksmsbd.net/api/smsapi'),
        'sms_many_url' => env('BULKSMS_MANY_API_URL', 'http://bulksmsbd.net/api/smsapimany'),
        'balance_url' => env('BULKSMS_BALANCE_URL', 'http://bulksmsbd.net/api/getBalanceApi'),
        'allow_in_testing' => false,
    ],

    'sslcommerz' => [
        'store_id' => env('SSLCOMMERZ_STORE_ID', 'testbox'),
        'store_password' => env('SSLCOMMERZ_STORE_PASSWORD', 'testbox_live'),
        'is_sandbox' => env('SSLCOMMERZ_IS_SANDBOX', true),
        'live_redirect' => env('SSLCOMMERZ_LIVE_REDIRECT', false),
    ],

    'ai_microservice' => [
        'url' => env('AI_MICROSERVICE_URL', 'http://127.0.0.1:5000'),
        'timeout' => (float) env('AI_MICROSERVICE_TIMEOUT', 14.0),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'model' => env('GEMINI_MODEL', 'gemini-4-helium'),
        'fallback_model' => env('GEMINI_FALLBACK_MODEL', 'gemini-3.5-flash-lite'),
        'api_version' => env('GEMINI_API_VERSION', 'v1beta'),
        'thinking_level' => env('GEMINI_THINKING_LEVEL', 'minimal'),
        'enable_ai_chat' => filter_var(env('ENABLE_AI_CHAT', true), FILTER_VALIDATE_BOOLEAN),
        'timeout' => (float) env('GEMINI_TIMEOUT', 18.0),
    ],

    'reddit' => [
        'enabled' => filter_var(env('REDDIT_LOOKUP_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'client_id' => env('REDDIT_CLIENT_ID', ''),
        'client_secret' => env('REDDIT_CLIENT_SECRET', ''),
        'user_agent' => env('REDDIT_USER_AGENT', 'web:meramot.mistri.ai:v1.0 (by /u/meramot_bd)'),
        'timeout' => (float) env('REDDIT_TIMEOUT', 6.5),
        'allow_in_testing' => false,
    ],

    'gadget_specs' => [
        'enabled' => filter_var(env('GADGET_SPECS_LOOKUP_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'user_agent' => env('GADGET_SPECS_USER_AGENT', 'MeramotHardwareSpecService/1.0 (https://cse470-meramot-project.onrender.com)'),
        'timeout' => (float) env('GADGET_SPECS_TIMEOUT', 3.5),
        'allow_in_testing' => false,
    ],
];
