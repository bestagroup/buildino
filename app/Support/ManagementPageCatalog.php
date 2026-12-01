<?php

namespace App\Support;

/** Presentation metadata for completed dashboard pages, independent of deployment config caches. */
final class ManagementPageCatalog
{
    public const STRUCTURE_RESOURCES = ['complexes', 'buildings', 'blocks', 'floors', 'units'];

    public const FINANCE_TITLES = [
        'expense-categories' => 'دسته‌های هزینه',
        'charge-formulas' => 'فرمول شارژ',
        'charge-periods' => 'دوره شارژ',
        'expenses' => 'صورتحساب ساختمان',
        'wallet-cash' => 'دریافت و پرداخت',
        'bill-payments' => 'پرداخت قبوض',
        'incomes' => 'درآمدهای ساختمان',
        'bank-accounts' => 'حساب بانکی ساختمان',
        'charge-sms' => 'ارسال پیامک',
    ];

    public const CHARGE_TABS = ['expense-categories', 'charge-formulas', 'charge-periods', 'expenses', 'wallet-cash', 'bill-payments', 'incomes', 'bank-accounts', 'charge-sms'];

    public const FINANCE_GROUPS = [
        ['title' => 'صورتحساب و دریافت', 'resources' => ['invoice-installments', 'payments']],
        ['title' => 'شارژ ساختمان', 'resources' => ['expense-categories', 'charge-formulas', 'charge-periods']],
        ['title' => 'عملیات ساختمان', 'resources' => ['expenses', 'incomes', 'bank-accounts', 'wallet-payouts', 'bill-payments']],
        ['title' => 'وفاداری', 'resources' => ['loyalty-rules', 'loyalty-rewards', 'loyalty-claims']],
    ];
}
