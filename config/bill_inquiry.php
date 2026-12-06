<?php

return [
    'key' => env('BILL_INQUIRY_API_KEY'),
    'header' => env('BILL_INQUIRY_AUTH_HEADER', 'Authorization'),
    'prefix' => env('BILL_INQUIRY_AUTH_PREFIX', 'Bearer'),
    'method' => env('BILL_INQUIRY_METHOD', 'GET'),
    'identifier_fields' => [
        'water' => 'waterBillId',
        'electricity' => 'electricityBillId',
        'gas' => env('BILL_INQUIRY_GAS_IDENTIFIER_FIELD'),
    ],
    'endpoints' => [
        'electricity' => env('BILL_INQUIRY_ELECTRICITY_URL', 'https://bhub.satpay.ir/service/electricityBillInquiry'),
        'water' => env('BILL_INQUIRY_WATER_URL', 'https://bhub.satpay.ir/service/billInquiry/water'),
        'gas' => env('BILL_INQUIRY_GAS_URL'),
    ],
];
