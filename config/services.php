<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */
    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
    ],

    'payment' => [
        'driver' => env('PAYMENT_DRIVER', 'manual'),
        'valid_until' => env('MOBILE_MONEY_VALID_UNTIL', 'fin janvier 2027'),
        'mobile_money' => [
            'orange_money' => [
                'code' => 'orange_money',
                'label' => 'Orange Money',
                'number' => env('MOBILE_MONEY_ORANGE_NUMBER', '07 05 18 83 75'),
            ],
            'wave' => [
                'code' => 'wave',
                'label' => 'Wave',
                'number' => env('MOBILE_MONEY_WAVE_NUMBER', '05 02 74 97 97'),
            ],
            'mtn_momo' => [
                'code' => 'mtn_momo',
                'label' => 'MTN Mobile Money',
                'number' => env('MOBILE_MONEY_MTN_NUMBER', '05 02 74 97 97'),
            ],
        ],
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

];
