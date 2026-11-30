<?php
declare(strict_types=1);
namespace Topsort;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

final class SDKInvalidRequestTest extends TestCase
{
    /** @var MockHandler */
    private $mock;

    private function makeSdk(array $headers = []): SDK
    {
        $this->mock = new MockHandler([new Response(200, [], '{}')]);
        $client = new Client([
            'base_uri' => 'https://api.topsort.com',
            'handler' => HandlerStack::create($this->mock),
            'headers' => $headers,
        ]);

        $sdk = new SDK('test-api-key');
        $clientProperty = new \ReflectionProperty(SDK::class, 'client');
        $clientProperty->setAccessible(true);
        $clientProperty->setValue($sdk, $client);

        return $sdk;
    }

    /**
     * "camión" stored as Latin-1, and "обувь" (shoes) stored as cp1251.
     * @return array<string, array{string}>
     */
    public function nonUtf8Provider(): array
    {
        return [
            'latin-1' => ["cami\xF3n"],
            'cp1251' => ["\xEE\xE1\xF3\xE2\xFC"],
        ];
    }

    private function assertInvalidRequest(callable $call, string $message): void
    {
        try {
            $call();
            $this->fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            $this->assertInstanceOf(TopsortException::class, $e);
            $this->assertInstanceOf(\GuzzleHttp\Exception\InvalidArgumentException::class, $e->getPrevious());
            $this->assertStringStartsWith($message . ': the request body could not be JSON encoded', $e->getMessage());
            // Nothing was sent: the queued response is still there.
            $this->assertCount(1, $this->mock);
        }
    }

    /**
     * @dataProvider nonUtf8Provider
     */
    public function testAuctionWithNonUtf8TextThrowsInvalidRequest(string $text): void
    {
        $sdk = $this->makeSdk();
        $this->assertInvalidRequest(function () use ($sdk, $text) {
            $sdk->create_auction(2, null, null, null, $text);
        }, 'Auction creation failed');
    }

    /**
     * @dataProvider nonUtf8Provider
     */
    public function testBannerAuctionWithNonUtf8TextThrowsInvalidRequest(string $text): void
    {
        $sdk = $this->makeSdk();
        $this->assertInvalidRequest(function () use ($sdk, $text) {
            $sdk->create_banner_auction(['slots' => 1, 'slotId' => 'home-banner', 'searchQuery' => $text]);
        }, 'Auction creation failed');
    }

    /**
     * @dataProvider nonUtf8Provider
     */
    public function testEventWithNonUtf8TextThrowsInvalidRequest(string $text): void
    {
        $sdk = $this->makeSdk();
        $this->assertInvalidRequest(function () use ($sdk, $text) {
            $sdk->report_click([
                'placement' => ['path' => '/search/' . $text],
                'resolvedBidId' => 'bid-123',
                'opaqueUserId' => 'user-456',
            ]);
        }, 'Event creation failed');
    }

    public function testApiKeyWithTrailingNewlineThrowsInvalidRequest(): void
    {
        // Same Authorization header the SDK constructor builds from a key read from an env file.
        $sdk = $this->makeSdk(['Authorization' => "Bearer test-api-key\n"]);
        try {
            $sdk->create_auction(2, ['ids' => ['p1']]);
            $this->fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            $this->assertInstanceOf(TopsortException::class, $e);
            $this->assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
            $this->assertNotInstanceOf(\GuzzleHttp\Exception\InvalidArgumentException::class, $e->getPrevious());
            $this->assertStringStartsWith('Auction creation failed: the request is invalid', $e->getMessage());
            $this->assertStringNotContainsString('test-api-key', $e->getMessage());
            $this->assertStringNotContainsString('test-api-key', (string) $e);
            $this->assertCount(1, $this->mock);
        }
    }

    public function testValidUtf8TextIsSentUnchanged(): void
    {
        $sdk = $this->makeSdk();
        $sdk->create_auction(2, null, null, null, 'camión')->wait();

        $request = $this->mock->getLastRequest();
        $this->assertNotNull($request);
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('camión', $body['auctions'][0]['searchQuery']);
    }
}
