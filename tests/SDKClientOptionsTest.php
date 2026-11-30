<?php
declare(strict_types=1);
namespace Topsort;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

final class SDKClientOptionsTest extends TestCase
{
    /**
     * Sends one auction and returns the history entry, with the request and the options it was sent with.
     *
     * @param array<string, mixed> $clientOptions
     */
    private static function sendAuction(array $clientOptions = []): array
    {
        $requestHistory = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"results":[]}')]));
        $stack->push(Middleware::history($requestHistory));

        $sdk = new SDK('test-api-key', array_merge($clientOptions, ['handler' => $stack]));
        $sdk->create_auction(1, ['p1'])->wait();

        return $requestHistory[0];
    }

    public function testDefaultTimeoutsAreApplied(): void
    {
        $sent = self::sendAuction();

        $this->assertSame(2.0, $sent['options']['connect_timeout']);
        $this->assertSame(5.0, $sent['options']['timeout']);
        $this->assertSame('https://api.topsort.com/v2/auctions', (string) $sent['request']->getUri());
    }

    public function testClientOptionsOverrideTheDefaults(): void
    {
        $sent = self::sendAuction([
            'connect_timeout' => 0.5,
            'timeout' => 1.5,
            'base_uri' => 'https://proxy.example.com',
        ]);

        $this->assertSame(0.5, $sent['options']['connect_timeout']);
        $this->assertSame(1.5, $sent['options']['timeout']);
        $this->assertSame('https://proxy.example.com/v2/auctions', (string) $sent['request']->getUri());
    }

    public function testSdkHeadersCannotBeOverriddenButOtherHeadersAreSent(): void
    {
        $sent = self::sendAuction([
            'headers' => [
                'authorization' => 'Bearer someone-else',
                'User-Agent' => 'custom-agent',
                'X-Request-Id' => 'req-1',
            ],
        ]);
        $request = $sent['request'];

        $this->assertSame(['Bearer test-api-key'], $request->getHeader('Authorization'));
        $this->assertSame(['Topsort/PHP-SDK ' . TOPSORT_SDK_VERSION], $request->getHeader('User-Agent'));
        $this->assertSame(['req-1'], $request->getHeader('X-Request-Id'));
    }
}
