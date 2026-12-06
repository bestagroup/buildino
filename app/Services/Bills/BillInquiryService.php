<?php

namespace App\Services\Bills;

use App\Models\Building;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class BillInquiryService
{
    public function inquire(Building $building, int $userId, array $data): array
    {
        $url = config('bill_inquiry.endpoints.'.$data['bill_type']);
        $field = config('bill_inquiry.identifier_fields.'.$data['bill_type']);
        abort_unless(is_string($field) && $field !== '', 503, 'استعلام این نوع قبض هنوز تنظیم نشده است.');
        $key = config('bill_inquiry.key');
        abort_unless($url && $key && str_starts_with($url, 'https://'), 503, 'سرویس استعلام قبض هنوز تنظیم نشده است.');
        $method = strtoupper(config('bill_inquiry.method'));
        abort_unless(in_array($method, ['GET', 'POST'], true), 503, 'روش درخواست استعلام تنظیم نشده است.');
        try {
            $response = Http::acceptJson()->withHeaders([
                config('bill_inquiry.header') => trim(config('bill_inquiry.prefix').' '.$key),
            ])->connectTimeout(5)->timeout(20)->withoutRedirecting()->send($method, $url, [
                $method === 'GET' ? 'query' : 'json' => [$field => $data['bill_identifier']],
            ]);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            abort(502, 'ارتباط با سرویس استعلام برقرار نشد؛ دوباره تلاش کنید.');
        }
        $result = $response->json('result');
        abort_unless($response->successful() && is_array($result), 502, 'پاسخ سرویس استعلام معتبر نیست.');
        $amount = $result['amount'] ?? null;
        abort_unless((is_int($amount) || is_string($amount) && ctype_digit($amount)) && strlen((string) $amount) <= 15, 502, 'مبلغ پاسخ سرویس معتبر نیست.');
        $amount = (int) $amount;
        abort_unless($amount >= 0, 502, 'مبلغ پاسخ سرویس معتبر نیست.');
        $details = [];
        foreach (['date', 'info.previousReadingDate', 'info.currentReadingDate', 'info.period'] as $path) {
            $value = data_get($result, $path);
            abort_unless(is_scalar($value) && strlen((string) $value) <= 100, 502, 'اطلاعات دوره در پاسخ سرویس کامل نیست.');
            $details[$path] = (string) $value;
        }
        $quote = [...$data, 'amount' => $amount, 'details' => $details, 'currency' => 'IRR',
            'building_id' => $building->id, 'user_id' => $userId, 'expires_at' => now()->addMinutes(10)->timestamp];
        return ['amount' => $amount, 'currency' => 'IRR', 'details' => $details, 'inquiry_token' => Crypt::encryptString(json_encode($quote, JSON_THROW_ON_ERROR))];
    }

    public function resolve(string $token, Building $building, int $userId, array $data): array
    {
        try { $quote = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR); }
        catch (\Throwable $e) { $quote = null; }
        if (!is_array($quote) || $quote['building_id'] !== $building->id || $quote['user_id'] !== $userId
            || $quote['expires_at'] <= now()->timestamp || $quote['bill_type'] !== $data['bill_type'] || $quote['bill_identifier'] !== ($data['bill_identifier'] ?? null)) {
            throw ValidationException::withMessages(['inquiry_token' => ['استعلام معتبر نیست یا منقضی شده است؛ دوباره استعلام بگیرید.']]);
        }
        $amount = $quote['amount'];
        if ($building->currency === 'IRT') {
            abort_unless($amount % 10 === 0, 422, 'مبلغ ریالی قابل تبدیل دقیق به تومان نیست.');
            $amount = intdiv($amount, 10);
        } else abort_unless($building->currency === 'IRR', 422, 'واحد پول ساختمان پشتیبانی نمی‌شود.');
        return [...$data, 'amount' => $amount, 'provider' => 'bill_inquiry', 'provider_payload' => $quote];
    }
}
