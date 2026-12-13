<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * URIs excluded from CSRF verification (SSLCommerz cross-site callbacks & IPN).
     *
     * @var array<int, string>
     */
    protected $except = [
        '/payment/success',
        '/payment/fail',
        '/payment/cancel',
        '/payment/ipn',
        '/payment/pay-via-ajax',
    ];
}
