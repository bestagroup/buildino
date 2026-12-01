<?php

namespace Tests\Support;

use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentGatewayInitiationService;
use App\Services\Payments\PaymentGatewayVerificationService;

trait VerifiesGatewayPayments
{
    private function verifyGatewayPayment(Payment $payment, User $actor): Payment
    {
        $transaction = $payment->paymentTransactions()->first();
        $gateway = $transaction?->gateway ?: 'fake';
        config(['payment_gateways.gateways.'.$gateway => ['driver' => 'fake', 'enabled' => true]]);
        if (! $transaction?->authority) {
            $transaction = app(PaymentGatewayInitiationService::class)->initiate($payment, $gateway,
                $transaction?->idempotency_key ?: 'test-gateway:'.$payment->uuid, $actor);
        }

        return app(PaymentGatewayVerificationService::class)->verify($transaction);
    }
}
