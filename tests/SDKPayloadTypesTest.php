<?php
declare(strict_types=1);
namespace Topsort;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * The engine decodes the body into typed structs and rejects the whole request with 400
 * when a field has the wrong JSON type, so the SDK must send the types it expects.
 */
final class SDKPayloadTypesTest extends TestCase
{
    /** @var array */
    private $requestHistory = [];

    private function makeSdk(): SDK
    {
        $this->requestHistory = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"results":[]}')]));
        $stack->push(Middleware::history($this->requestHistory));

        $sdk = new SDK('test-api-key');
        $clientProperty = new \ReflectionProperty(SDK::class, 'client');
        $clientProperty->setAccessible(true);
        $clientProperty->setValue($sdk, new Client([
            'base_uri' => 'https://api.topsort.com',
            'handler' => $stack,
        ]));

        return $sdk;
    }

    /**
     * Decoded without the assoc flag, so a JSON object stays a \stdClass and is not
     * confused with a JSON array.
     */
    private function sentBody(): \stdClass
    {
        return json_decode((string) $this->requestHistory[0]['request']->getBody());
    }

    public function testFilteredProductIdsAndQualityScoresAreSentAsArrays(): void
    {
        $products = array_filter(['p-1', '', 'p-3']);
        $scores = array_filter([0.5, 0.0, 0.9]);

        $this->makeSdk()->create_auction(2, $products, $scores)->wait();

        $sent = $this->sentBody()->auctions[0]->products;
        $this->assertSame(['p-1', 'p-3'], $sent->ids);
        $this->assertSame([0.5, 0.9], $sent->qualityScores);
    }

    public function testIntegerProductIdsAreSentAsStrings(): void
    {
        $this->makeSdk()->create_auction(1, [101, 102])->wait();

        $this->assertSame(['101', '102'], $this->sentBody()->auctions[0]->products->ids);
    }

    public function testIntegerCategoryIdIsSentAsString(): void
    {
        $this->makeSdk()->create_auction(1, null, null, 42)->wait();

        $this->assertSame('42', $this->sentBody()->auctions[0]->category->id);
    }

    public function testStringSlotsAreSentAsIntegers(): void
    {
        $this->makeSdk()->create_auction('3', ['p-1'])->wait();
        $this->assertSame(3, $this->sentBody()->auctions[0]->slots);

        $this->makeSdk()->create_banner_auction(['slots' => '2', 'slotId' => 'home-top'])->wait();
        $this->assertSame(2, $this->sentBody()->auctions[0]->slots);
    }

    public function testUniqueBannerCategoryIdsAreSentAsArrayOfStrings(): void
    {
        $ids = array_unique([7, 7, 'c-shoes']);

        $this->makeSdk()->create_banner_auction([
            'slots' => 1,
            'slotId' => 'home-top',
            'category' => ['ids' => $ids],
        ])->wait();

        $this->assertSame(['7', 'c-shoes'], $this->sentBody()->auctions[0]->category->ids);
    }

    public function testIntegerBannerCategoryIdIsSentAsString(): void
    {
        $this->makeSdk()->create_banner_auction([
            'slots' => 1,
            'slotId' => 'home-top',
            'category' => ['id' => 42],
        ])->wait();

        $this->assertSame('42', $this->sentBody()->auctions[0]->category->id);
    }

    public function testStringQuantityIsSentAsInteger(): void
    {
        $this->makeSdk()->report_purchase([
            'opaqueUserId' => 'user-1',
            'items' => [['productId' => 'p-1', 'quantity' => '2', 'unitPrice' => 10.5]],
        ])->wait();

        $this->assertSame(2, $this->sentBody()->purchases[0]->items[0]->quantity);
    }

    public function testStringUnitPriceIsSentAsNumber(): void
    {
        $this->makeSdk()->report_purchase([
            'opaqueUserId' => 'user-1',
            'items' => [['productId' => 'p-1', 'unitPrice' => '12.95']],
        ])->wait();

        $this->assertSame(12.95, $this->sentBody()->purchases[0]->items[0]->unitPrice);
    }

    public function testIntegerProductAndVendorIdsAndFilteredItemsAreNormalized(): void
    {
        $items = array_filter([
            ['productId' => 'p-0', 'unitPrice' => 0],
            ['productId' => 101, 'vendorId' => 7, 'unitPrice' => 5.25],
        ], function (array $item) { return $item['unitPrice'] > 0; });

        $this->makeSdk()->report_purchase(['opaqueUserId' => 'user-1', 'items' => $items])->wait();

        $sentItems = $this->sentBody()->purchases[0]->items;
        $this->assertIsArray($sentItems);
        $this->assertCount(1, $sentItems);
        $this->assertSame('101', $sentItems[0]->productId);
        $this->assertSame('7', $sentItems[0]->vendorId);
        $this->assertSame(5.25, $sentItems[0]->unitPrice);
    }

    public function testQualityScoresArePairedWithProductsByKey(): void
    {
        $products = ['a' => 'p-2', 'b' => 'p-1'];
        $scores = ['b' => 0.1, 'a' => 0.9];

        $this->makeSdk()->create_auction(2, $products, $scores)->wait();

        $sent = $this->sentBody()->auctions[0]->products;
        $this->assertSame(['p-2', 'p-1'], $sent->ids);
        $this->assertSame([0.9, 0.1], $sent->qualityScores);
    }

    public function testProductWithoutQualityScoreUnderSameKeyThrowsBeforeSending(): void
    {
        $products = array_filter(['p-1', '', 'p-3']);
        $scores = array_filter([0.0, 0.5, 0.9]);

        $this->expectException(TopsortException::class);
        try {
            $this->makeSdk()->create_auction(2, $products, $scores);
        } finally {
            $this->assertCount(0, $this->requestHistory);
        }
    }

    public function testMalformedNumericPurchaseValuesAreSentUnchanged(): void
    {
        $this->makeSdk()->report_purchase([
            'opaqueUserId' => 'user-1',
            'items' => [
                ['productId' => 'p-1', 'quantity' => '1.5', 'unitPrice' => '12,50'],
                ['productId' => 'p-2', 'quantity' => 1, 'unitPrice' => '1,299.00'],
            ],
        ])->wait();

        $items = $this->sentBody()->purchases[0]->items;
        $this->assertSame('1.5', $items[0]->quantity);
        $this->assertSame('12,50', $items[0]->unitPrice);
        $this->assertSame('1,299.00', $items[1]->unitPrice);
    }

    public function testNonIntegralSlotsAreSentUnchanged(): void
    {
        $this->makeSdk()->create_auction('2.5', ['p-1'])->wait();

        $this->assertSame('2.5', $this->sentBody()->auctions[0]->slots);
    }

    public function testNonScalarIdsArePassedThroughToJsonEncode(): void
    {
        $id = new class implements \JsonSerializable {
            public function jsonSerialize(): string
            {
                return 'p-obj';
            }
        };

        $this->makeSdk()->create_auction(1, [$id])->wait();
        $this->assertSame(['p-obj'], $this->sentBody()->auctions[0]->products->ids);

        $this->makeSdk()->report_purchase([
            'opaqueUserId' => 'user-1',
            'items' => [['productId' => $id, 'vendorId' => $id, 'unitPrice' => 1.0]],
        ])->wait();
        $item = $this->sentBody()->purchases[0]->items[0];
        $this->assertSame('p-obj', $item->productId);
        $this->assertSame('p-obj', $item->vendorId);
    }

    public function testObjectBannerCategoryIsPassedThrough(): void
    {
        $this->makeSdk()->create_banner_auction([
            'slots' => 1,
            'slotId' => 'home-top',
            'category' => json_decode('{"id": "c-1"}'),
        ])->wait();

        $this->assertSame('c-1', $this->sentBody()->auctions[0]->category->id);
    }

    public function testCorrectPurchaseIsSentUnchanged(): void
    {
        $this->makeSdk()->report_purchase([
            'opaqueUserId' => 'user-1',
            'items' => [['productId' => 'p-1', 'quantity' => 2, 'unitPrice' => 12.95, 'vendorId' => 'v-1']],
        ])->wait();

        $item = $this->sentBody()->purchases[0]->items[0];
        $this->assertEquals(
            (object) ['productId' => 'p-1', 'quantity' => 2, 'unitPrice' => 12.95, 'vendorId' => 'v-1'],
            $item
        );
    }
}
