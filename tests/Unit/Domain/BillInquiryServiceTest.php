<?php
namespace Tests\Unit\Domain;

use App\Models\Building;
use App\Services\Bills\BillInquiryService;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillInquiryServiceTest extends TestCase
{
    public function test_electricity_uses_get_and_its_own_parameter(): void
    {
        config(['bill_inquiry.key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['result' => ['amount' => 100, 'date' => '1405/09/15', 'info' => ['previousReadingDate' => '1405/07/01', 'currentReadingDate' => '1405/09/01', 'period' => '4']]])]);
        $building = new Building; $building->id = 4;
        app(BillInquiryService::class)->inquire($building, 7, ['bill_type' => 'electricity', 'bill_identifier' => '00123456789']);
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://bhub.satpay.ir/service/electricityBillInquiry?')
            && $request['electricityBillId'] === '00123456789' && !isset($request['waterBillId']));
    }

    public function test_unconfigured_gas_never_sends_a_request(): void
    {
        Http::fake();
        config(['bill_inquiry.identifier_fields.gas' => null]);
        try {
            app(BillInquiryService::class)->inquire(new Building, 7, ['bill_type' => 'gas', 'bill_identifier' => '00123456789']);
            $this->fail('Missing gas configuration accepted');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            Http::assertNothingSent();
        }
    }

    public function test_inquiry_maps_response_and_signed_quote_rejects_tampering_and_expiration(): void
    {
        config(['bill_inquiry.endpoints.water' => 'https://bills.example.test/water', 'bill_inquiry.key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['result' => ['amount' => 14543000, 'date' => '1405/09/15', 'info' => ['previousReadingDate' => '1405/07/01', 'currentReadingDate' => '1405/09/01', 'period' => '4']]])]);
        $building = new Building; $building->id = 4; $building->currency = 'IRT';
        $data = ['bill_type' => 'water', 'bill_identifier' => '00123456789'];
        $service = app(BillInquiryService::class);
        $result = $service->inquire($building, 7, $data);
        $this->assertSame(14543000, $result['amount']);
        $this->assertSame('4', $result['details']['info.period']);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-key') && $request['waterBillId'] === '00123456789');
        $resolved = $service->resolve($result['inquiry_token'], $building, 7, [...$data, 'amount' => 1]);
        $this->assertSame(1454300, $resolved['amount']);
        try { $service->resolve($result['inquiry_token'], $building, 8, $data); $this->fail('Actor binding required'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('inquiry_token', $e->errors()); }
        $this->travel(11)->minutes();
        $this->expectException(ValidationException::class);
        $service->resolve($result['inquiry_token'], $building, 7, $data);
    }
}
