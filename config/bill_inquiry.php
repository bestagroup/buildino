<?php

return [
    'key' => env('BILL_INQUIRY_API_KEY'),
    'header' => env('BILL_INQUIRY_AUTH_HEADER', 'Authorization'),
    'prefix' => env('BILL_INQUIRY_AUTH_PREFIX', 'Bearer'),
    'method' => env('BILL_INQUIRY_METHOD', 'GET'),
    'identifier_field' => env('BILL_INQUIRY_IDENTIFIER_FIELD', 'bill_identifier'),
    'endpoints' => [
        'electricity' => env('BILL_INQUIRY_ELECTRICITY_URL'),
        'water' => env('BILL_INQUIRY_WATER_URL'),
    ],
];
