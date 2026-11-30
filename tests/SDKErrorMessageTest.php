<?php
declare(strict_types=1);
namespace Topsort;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

final class SDKErrorMessageTest extends TestCase
{
    /**
     * @param Response|\Throwable $response
     */
    private function makeSdkWithMockResponse($response): SDK
    {
        return new SDK('test-api-key', [
            'handler' => HandlerStack::create(new MockHandler([$response])),
        ]);
    }

    public function testApiErrorBodyIsIncludedInExceptionMessage(): void
    {
        $errorBody = '{"errors":[{"error":"bad_request","message":"invalid resolvedBidId"}]}';
        $sdk = $this->makeSdkWithMockResponse(new Response(400, [], $errorBody));

        try {
            $sdk->report_click(['resolvedBidId' => 'bid-123', 'opaqueUserId' => 'user-456'])->wait();
            $this->fail('Expected TopsortException');
        } catch (TopsortException $e) {
            $this->assertSame('Event creation failed: Content: ' . $errorBody, $e->getMessage());
        }
    }

    public function testInvalidEventTypeIsNamedInExceptionMessage(): void
    {
        $sdk = $this->makeSdkWithMockResponse(new Response(204));
        $createEvent = new \ReflectionMethod(SDK::class, 'create_event');
        $createEvent->setAccessible(true);

        $this->expectExceptionMessage('Invalid event type: pageview');

        $createEvent->invoke($sdk, 'pageview', ['opaqueUserId' => 'user-456']);
    }

    public function testEmptyErrorBodyFallsBackToTheGuzzleMessage(): void
    {
        $sdk = $this->makeSdkWithMockResponse(new Response(500));

        try {
            $sdk->report_click(['resolvedBidId' => 'bid-123', 'opaqueUserId' => 'user-456'])->wait();
            $this->fail('Expected TopsortException');
        } catch (TopsortException $e) {
            $this->assertStringStartsWith('Event creation failed: Message:', $e->getMessage());
            $this->assertStringContainsString('500 Internal Server Error', $e->getMessage());
        }
    }

    public function testConnectionErrorNamesTheUrl(): void
    {
        $request = new Request('POST', 'https://api.topsort.com/v2/events');
        $sdk = $this->makeSdkWithMockResponse(new ConnectException('Connection refused', $request, null, ['errno' => 7]));

        $this->expectException(TopsortException::class);
        $this->expectExceptionMessage('Event creation failed: Could not connect to https://api.topsort.com/v2/events');

        $sdk->report_click(['resolvedBidId' => 'bid-123', 'opaqueUserId' => 'user-456'])->wait();
    }

    public function testCurlTimeoutIsReportedAsTimedOut(): void
    {
        $request = new Request('POST', 'https://api.topsort.com/v2/auctions');
        $sdk = $this->makeSdkWithMockResponse(
            new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28])
        );

        $this->expectException(TopsortException::class);
        $this->expectExceptionMessage('Auction creation failed: Request to https://api.topsort.com/v2/auctions timed out');

        $sdk->create_auction(1, ['p1'])->wait();
    }

    public function testStreamHandlerTimeoutIsReportedAsTimedOut(): void
    {
        $request = new Request('POST', 'https://api.topsort.com/v2/events');
        $sdk = $this->makeSdkWithMockResponse(new ConnectException('Connection timed out', $request));

        $this->expectException(TopsortException::class);
        $this->expectExceptionMessage('Event creation failed: Request to https://api.topsort.com/v2/events timed out');

        $sdk->report_click(['resolvedBidId' => 'bid-123', 'opaqueUserId' => 'user-456'])->wait();
    }
}
