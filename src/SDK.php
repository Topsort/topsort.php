<?php

declare(strict_types=1);

namespace Topsort;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\RequestResponse;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;

define("TOPSORT_SDK_VERSION", "v4.0.0");

/**
*  A sample class
*
*  Use this section to define what this class is doing, the PHPDocumentator will use this
*  to automatically generate an API documentation using this information.
*
*  @author Pablo Reszczynski
*/
class SDK
{
    /**
     * Types
     * @psalm-type Placement=array{path: string, position?: int, page?: int, pageSize?: int, productId?: string, categoryIds?: array<string>, searchQuery?: string}
     * @psalm-type Entity=array{type: string, id: string}
     * @psalm-type Impression=array{placement: Placement, entity?: Entity, resolvedBidId?: string, id?: string, opaqueUserId: string, occurredAt?: \DateTime}
     * @psalm-type Click=array{placement?: Placement, entity?: Entity, resolvedBidId?: string, id?: string, opaqueUserId: string, occurredAt?: \DateTime}
     * @psalm-type Render=array{resolvedBidId: string, placement?: Placement, id?: string, opaqueUserId?: string, occurredAt?: \DateTime}
     * @psalm-type RenderOptions=array{placement?: Placement, id?: string, opaqueUserId?: string, occurredAt?: \DateTime}
     * @psalm-type PurchaseItem=array{productId: string, quantity?: int, unitPrice: float|int, vendorId?: string}
     * @psalm-type Purchase=array{occurredAt?: \DateTime, id?: string, opaqueUserId: string, items?: array<PurchaseItem>}
     * @psalm-type BannerOptions=array{slots: int, slotId: string, category?: array{id: string}|array{ids: array<string>}, searchQuery?: string, device?: string, opaqueUserId?: string}
     */

    /** @var string */
    private $api_key;
    /** @var Client */
    private $client;


    /**
     * @param string $api_key
     * @param array<string, mixed> $clientOptions Guzzle client options, merged over the SDK
     *        defaults (connect_timeout 2 s, timeout 5 s). The SDK's Authorization and
     *        User-Agent headers always win over headers passed here.
     */
    public function __construct(string $api_key, array $clientOptions = [])
    {
        $this->api_key = $api_key;
        $sdkHeaders = [
          'Authorization' => "Bearer {$api_key}",
          'User-Agent' => "Topsort/PHP-SDK ".TOPSORT_SDK_VERSION,
          'X-User-Agent' => "Topsort/PHP-SDK ".TOPSORT_SDK_VERSION
        ];
        // Guzzle defaults to 0 (wait forever), which can hang the PHP request rendering the page.
        $options = array_merge([
          'base_uri' => "https://api.topsort.com",
          'connect_timeout' => 2.0,
          'timeout' => 5.0,
        ], $clientOptions);
        // Header names are case-insensitive, so drop any caller header that would shadow an SDK one.
        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $sdkHeaderNames = array_map('strtolower', array_keys($sdkHeaders));
        foreach (array_keys($headers) as $name) {
            if (in_array(strtolower((string) $name), $sdkHeaderNames, true)) {
                unset($headers[$name]);
            }
        }
        $options['headers'] = array_merge($headers, $sdkHeaders);
        $this->client = new Client($options);
    }

    /**
     * Creates an auction between products for promotion slots. The winners are returned.
     * The winners should be promoted on the website by moving the products up in the results
     * list or rendering them in a special location on the page.
     *
     * @param int $slots
     * @param array<string>|null $products
     * @param array<float>|null $qualityScores
     * @param string $category
     * @param string $searchQuery
     * @param string|null $opaqueUserId The same user ID sent on events, so purchases can be attributed.
     * @return PromiseInterface
     * @throws InvalidAuctionException when products, category and searchQuery are all set, before any request is sent
     */
    public function create_auction($slots, ?array $products = null, ?array $qualityScores = null, $category = null, $searchQuery = null, ?string $opaqueUserId = null)
    {
        $auction = [
          "type" => "listings",
          "slots" => $slots,
        ];
        if ($opaqueUserId !== null) {
          $auction["opaqueUserId"] = $opaqueUserId;
        }
        if ($products && $category && $searchQuery) {
            throw new InvalidAuctionException(
                "An auction accepts at most two of products, category and searchQuery, but all three were given"
            );
        }
        if ($products) {
            $auction["products"] = [
            "ids" => $products,
          ];
          if ($qualityScores) {
              $auction["products"]["qualityScores"] = $qualityScores;
          }
        }
        if ($category) {
          $auction["category"] = [
            "id" => $category,
          ];
        }
        if ($searchQuery) {
          $auction["searchQuery"] = $searchQuery;
        }
        $body = [
          "auctions" => [
            $auction
          ]
        ];
        return $this->client->requestAsync('POST', '/v2/auctions', [
         'json' => $body
     ])->then(
         $this->handleResponse(),
         $this->handleException('Auction creation failed')
     );
    }

    /**
     *  Creates a banner auction
     *
     *  @param BannerOptions $bannerOptions
     *  @return PromiseInterface
     */
    public function create_banner_auction(array $bannerOptions)
    {
        $auction = array_merge([
       'type' => 'banners',
     ], $bannerOptions);
        $body = [
       'auctions' => [
         $auction
       ]
     ];
        return $this->client->requestAsync('POST', '/v2/auctions', [
       'json' => $body
     ])->then(
         $this->handleResponse(),
         $this->handleException('Auction creation failed')
     );
    }

    /**
     * All events are described by a single JSON object, an ImpressionEvent, ClickEvent,
     * PurchaseEvent or RenderEvent. All event types have an eventType field and an id field.
     * id is supplied by the marketplace.
     *
     * @param 'impression'|'click'|'purchase'|'render' $event_type
     * @param Impression|Click|Purchase|Render $data
     * @return PromiseInterface | null
     * @throws InvalidEventException when opaqueUserId is missing, before any request is sent
     */
    private function create_event(string $event_type, array $data)
    {
        if (!isset($data["occurredAt"])) {
            $data["occurredAt"] = new \DateTime();
        }
        // json_encode turns a DateTime into an object; the API expects an RFC 3339 string.
        if ($data["occurredAt"] instanceof \DateTimeInterface) {
            $data["occurredAt"] = $data["occurredAt"]->format(\DateTimeInterface::RFC3339_EXTENDED);
        }
        if (!isset($data["id"])) {
            $data["id"] = uniqid();
        }
        // The SDK cannot mint a stable user id server-side: a cookie set here is lost once
        // output has started, and does not exist in CLI or background jobs.
        if (!isset($data["opaqueUserId"]) || !is_string($data["opaqueUserId"]) || trim($data["opaqueUserId"]) === '') {
            throw new InvalidEventException(
                "opaqueUserId is required: pass a non-empty string that identifies the user across sessions"
            );
        }

        if (strtolower($event_type) === 'impression') {
          $payload = [
            'impressions' => [$data],
          ];
        } else if (strtolower($event_type) === 'click') {
          $payload = [
            'clicks' => [$data],
          ];
        } else if (strtolower($event_type) === 'purchase') {
          $payload = [
            'purchases' => [$data],
          ];
        } else if (strtolower($event_type) === 'render') {
          $payload = [
            'renders' => [$data],
          ];
        } else {
          throw new \Exception("Invalid event type: {$event_type}");
        }
        return $this->client->requestAsync('POST', '/v2/events', [
         'json' => $payload
      ])->then(
          $this->handleResponse(),
          $this->handleException('Event creation failed')
      );
    }

    /**
     * @param Click $data
     * @return PromiseInterface | null
     * @throws InvalidEventException when opaqueUserId is missing, before any request is sent
     */
    public function report_click(array $data)
    {
        return $this->create_event('click', $data);
    }

    /**
     * Renders are sponsored-only: unlike clicks and impressions, there is no organic
     * `entity` fallback, so resolvedBidId is required.
     *
     * @param string $resolvedBidId
     * @param RenderOptions $data
     * @return PromiseInterface | null
     * @throws InvalidEventException when opaqueUserId is missing, before any request is sent
     */
    public function report_render(string $resolvedBidId, array $data = [])
    {
        $data['resolvedBidId'] = $resolvedBidId;
        return $this->create_event('render', $data);
    }

    /**
     * @param Impression $data
     * @return PromiseInterface | null
     * @throws InvalidEventException when opaqueUserId is missing, before any request is sent
     */
    public function report_impressions(array $data)
    {
        return $this->create_event('impression', $data);
    }

    /**
     * @param Purchase $data
     * @return PromiseInterface | null
     * @throws InvalidEventException when opaqueUserId is missing, before any request is sent
     */
    public function report_purchase(array $data)
    {
        return $this->create_event('purchase', $data);
    }

    /**
     * @return callable(ResponseInterface): array
    */
    private function handleResponse()
    {
        return function (ResponseInterface $res) {
            return json_decode($res->getBody()->getContents(), true);
        };
    }

    /**
     * @param string $message
     * @return callable(TransferException): void
    */
    private function handleException(string $message)
    {
        return function (TransferException $err) use ($message) {
            if ($err instanceof RequestException) {
                $error_response = $err->getResponse();
                $error_response_content = $error_response ? (string) $error_response->getBody() : '';
                $error_message = ($error_response_content && $error_response_content != '')
            ? 'Content: ' . $error_response_content
            : 'Message:' . $err->getMessage();
                throw new TopsortException($message . ": " . $error_message, 0, $err);
            } elseif ($err instanceof ConnectException) {
                $url = $err->getRequest()->getUri();
                // cURL reports both timeouts as errno 28 (CURLE_OPERATION_TIMEDOUT); the stream
                // handler only says so in the message.
                $context = $err->getHandlerContext();
                if (($context['errno'] ?? null) === 28 || stripos($err->getMessage(), 'timed out') !== false) {
                    throw new TopsortException($message . ": Request to " . $url . " timed out", 0, $err);
                }
                throw new TopsortException($message . ": Could not connect to " . $url, 0, $err);
            }
        };
    }
}

class TopsortException extends \Exception
{
    /**
     * @param string $message
     * @param int $code
     * @param \Throwable|null $previous
     */
    public function __construct(string $message, int $code=0, ?\Throwable $previous=null)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return \string
     */
    public function __toString()
    {
        $previous = $this->getPrevious();
        $previous_message = $previous ? $previous->getMessage() : '';
        return __CLASS__ . " {$this->message}: {$previous_message}";
    }
}

/**
 * Thrown synchronously by the report_* methods when an event is invalid, before any request is sent.
 */
class InvalidEventException extends TopsortException
{
}

/**
 * Thrown synchronously by create_auction when an auction is invalid, before any request is sent.
 */
class InvalidAuctionException extends TopsortException
{
}
