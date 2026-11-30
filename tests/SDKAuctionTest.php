<?php
declare(strict_types=1);
namespace Topsort;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

final class SDKAuctionTest extends TestCase
{
    private function makeSdkWithMockClient(array &$requestHistory): SDK
    {
        $mock = new MockHandler([
            new Response(200, [], '{"results":[]}'),
        ]);
        $history = Middleware::history($requestHistory);
        $stack = HandlerStack::create($mock);
        $stack->push($history);

        $client = new Client([
            'base_uri' => 'https://api.topsort.com',
            'handler' => $stack,
        ]);

        $sdk = new SDK('test-api-key');
        $clientProperty = new \ReflectionProperty(SDK::class, 'client');
        $clientProperty->setAccessible(true);
        $clientProperty->setValue($sdk, $client);

        return $sdk;
    }

    private static function sentAuction(array $requestHistory): array
    {
        $body = json_decode((string) $requestHistory[0]['request']->getBody(), true);
        return $body['auctions'][0];
    }

    public function testCreateAuctionSendsOpaqueUserId(): void
    {
        $requestHistory = [];
        $sdk = $this->makeSdkWithMockClient($requestHistory);

        $sdk->create_auction(1, ['p-1', 'p-2'], null, null, null, 'user-123')->wait();

        $auction = self::sentAuction($requestHistory);
        $this->assertSame('user-123', $auction['opaqueUserId']);
        $this->assertSame(['ids' => ['p-1', 'p-2']], $auction['products']);
    }

    public function testCreateAuctionWithoutOpaqueUserIdOmitsTheField(): void
    {
        $requestHistory = [];
        $sdk = $this->makeSdkWithMockClient($requestHistory);

        $sdk->create_auction(1, ['p-1'])->wait();

        $this->assertArrayNotHasKey('opaqueUserId', self::sentAuction($requestHistory));
    }

    /**
     * @return array<string, array{0: array<string>|null, 1: string|null, 2: string|null, 3: array<string, mixed>}>
     */
    public static function contextCombinations(): array
    {
        $products = ['ids' => ['p-1', 'p-2']];
        $category = ['id' => 'c-shoes'];
        return [
            'no context' => [null, null, null, []],
            'products only' => [['p-1', 'p-2'], null, null, ['products' => $products]],
            'category only' => [null, 'c-shoes', null, ['category' => $category]],
            'searchQuery only' => [null, null, 'running shoes', ['searchQuery' => 'running shoes']],
            'products and category' => [['p-1', 'p-2'], 'c-shoes', null, ['products' => $products, 'category' => $category]],
            'products and searchQuery' => [['p-1', 'p-2'], null, 'running shoes', ['products' => $products, 'searchQuery' => 'running shoes']],
            'category and searchQuery' => [null, 'c-shoes', 'running shoes', ['category' => $category, 'searchQuery' => 'running shoes']],
        ];
    }

    /**
     * @dataProvider contextCombinations
     */
    public function testCreateAuctionSendsEveryContextGiven(?array $products, ?string $category, ?string $searchQuery, array $expectedContexts): void
    {
        $requestHistory = [];
        $sdk = $this->makeSdkWithMockClient($requestHistory);

        $sdk->create_auction(1, $products, null, $category, $searchQuery)->wait();

        $auction = self::sentAuction($requestHistory);
        $sentContexts = array_intersect_key($auction, array_flip(['products', 'category', 'searchQuery']));
        $this->assertEquals($expectedContexts, $sentContexts);
    }

    public function testCreateAuctionKeepsQualityScoresWithOtherContexts(): void
    {
        $requestHistory = [];
        $sdk = $this->makeSdkWithMockClient($requestHistory);

        $sdk->create_auction(1, ['p-1', 'p-2'], [0.5, 0.9], null, 'running shoes')->wait();

        $auction = self::sentAuction($requestHistory);
        $this->assertSame(['ids' => ['p-1', 'p-2'], 'qualityScores' => [0.5, 0.9]], $auction['products']);
        $this->assertSame('running shoes', $auction['searchQuery']);
    }

    public function testCreateAuctionWithAllThreeContextsThrowsBeforeSending(): void
    {
        $requestHistory = [];
        $sdk = $this->makeSdkWithMockClient($requestHistory);

        try {
            $sdk->create_auction(1, ['p-1'], null, 'c-shoes', 'running shoes');
            $this->fail('Expected InvalidAuctionException');
        } catch (InvalidAuctionException $e) {
            $this->assertInstanceOf(TopsortException::class, $e);
            $this->assertStringContainsString('at most two', $e->getMessage());
        }

        $this->assertCount(0, $requestHistory);
    }

    public function testCreateBannerAuctionSendsOpaqueUserId(): void
    {
        $requestHistory = [];
        $sdk = $this->makeSdkWithMockClient($requestHistory);

        $sdk->create_banner_auction(['slots' => 1, 'slotId' => 'home-top', 'opaqueUserId' => 'user-123'])->wait();

        $auction = self::sentAuction($requestHistory);
        $this->assertSame('banners', $auction['type']);
        $this->assertSame('user-123', $auction['opaqueUserId']);
    }
}
