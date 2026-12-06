<?php
namespace Tests\Unit\Domain;

use App\Models\Building;
use App\Services\Bills\BillInquiryService;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillInquiryServiceTest extends TestCase
{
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
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer test-key') && $request['bill_identifier'] === '00123456789');
        $resolved = $service->resolve($result['inquiry_token'], $building, 7, [...$data, 'amount' => 1]);
        $this->assertSame(1454300, $resolved['amount']);
        try { $service->resolve($result['inquiry_token'], $building, 8, $data); $this->fail('Actor binding required'); }
        catch (ValidationException $e) { $this->assertArrayHasKey('inquiry_token', $e->errors()); }
        $this->travel(11)->minutes();
        $this->expectException(ValidationException::class);
        $service->resolve($result['inquiry_token'], $building, 7, $data);
    }
}
