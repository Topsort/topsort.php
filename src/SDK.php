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
     * @throws TopsortException when a product has no quality score under the same key, before any request is sent
     * @throws InvalidAuctionException when products, category and searchQuery are all set, before any request is sent
     */
    public function create_auction($slots, ?array $products = null, ?array $qualityScores = null, $category = null, $searchQuery = null, ?string $opaqueUserId = null)
    {
        $auction = [
          "type" => "listings",
          "slots" => self::toIntValue($slots),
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
            "ids" => self::toStringList($products),
          ];
          if ($qualityScores) {
              $auction["products"]["qualityScores"] = self::alignQualityScores($products, $qualityScores);
          }
        }
        if ($category) {
          $auction["category"] = [
            "id" => self::toStringValue($category),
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
        return $this->post('/v2/auctions', $body, 'Auction creation failed');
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
        if (isset($auction['slots'])) {
            $auction['slots'] = self::toIntValue($auction['slots']);
        }
        if (isset($auction['category']) && is_array($auction['category'])) {
            if (isset($auction['category']['id'])) {
                $auction['category']['id'] = self::toStringValue($auction['category']['id']);
            }
            if (isset($auction['category']['ids']) && is_array($auction['category']['ids'])) {
                $auction['category']['ids'] = self::toStringList($auction['category']['ids']);
            }
        }
        $body = [
       'auctions' => [
         $auction
       ]
     ];
        return $this->post('/v2/auctions', $body, 'Auction creation failed');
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
        return $this->post('/v2/events', $payload, 'Event creation failed');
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
        if (isset($data['items']) && is_array($data['items'])) {
            $data['items'] = array_map([self::class, 'normalizePurchaseItem'], array_values($data['items']));
        }
        return $this->create_event('purchase', $data);
    }

    /**
     * Guzzle encodes the body before sending and throws its own \InvalidArgumentException
     * when it cannot (for example a string that is not valid UTF-8). It is rethrown as a
     * TopsortException, so one catch covers every SDK error. The text is not converted.
     * Guzzle also throws a plain \InvalidArgumentException for an invalid header value, for
     * example an API key that ends in a newline. It is rethrown the same way.
     *
     * @param string $path
     * @param array $body
     * @param string $message
     * @return PromiseInterface
     * @throws InvalidRequestException when the body cannot be JSON encoded or a header value is invalid, before any request is sent
     */
    private function post(string $path, array $body, string $message)
    {
        try {
            $promise = $this->client->requestAsync('POST', $path, [
                'json' => $body
            ]);
        } catch (\GuzzleHttp\Exception\InvalidArgumentException $err) {
            throw new InvalidRequestException(
                $message . ": the request body could not be JSON encoded (" . $err->getMessage() . ")",
                0,
                $err
            );
        } catch (\InvalidArgumentException $err) {
            throw new InvalidRequestException(
                $message . ": the request is invalid (a header value is not valid and is not shown"
                    . " because it may contain the API key)",
                0,
                $err
            );
        }
        return $promise->then(
            $this->handleResponse(),
            $this->handleException($message)
        );
    }

    /**
     * The engine rejects the whole body with 400 when a field has the wrong JSON type.
     * PHP sends an array with non-sequential keys (left by array_filter or array_unique)
     * as a JSON object, and sends values with the type they hold, so both are fixed here.
     *
     * @param array<int|string, mixed> $ids
     * @return list<mixed>
     */
    private static function toStringList(array $ids): array
    {
        return array_values(array_map([self::class, 'toStringValue'], $ids));
    }

    /**
     * Scores are paired with product ids by key, because re-indexing each array on its own
     * would pair them by position and give a score to the wrong product.
     *
     * @param array<int|string, mixed> $products
     * @param array<int|string, mixed> $qualityScores
     * @return list<mixed>
     * @throws TopsortException when a product has no score under the same key
     */
    private static function alignQualityScores(array $products, array $qualityScores): array
    {
        if ($products === array_values($products) && $qualityScores === array_values($qualityScores)) {
            return $qualityScores;
        }
        $aligned = [];
        foreach (array_keys($products) as $key) {
            if (!array_key_exists($key, $qualityScores)) {
                throw new TopsortException("Auction creation failed: no quality score for product at key {$key}");
            }
            $aligned[] = $qualityScores[$key];
        }
        return $aligned;
    }

    /**
     * Only scalars are cast. Anything else (an enum, an object, an array) is passed through
     * so json_encode serializes it as before, or the engine rejects it with an error.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function toStringValue($value)
    {
        if (is_int($value) || is_float($value) || is_string($value)) {
            return (string) $value;
        }
        return $value;
    }

    /**
     * Casts only numeric values that hold a whole number, so "1.5" or "abc" are sent
     * unchanged and the engine rejects them instead of receiving a truncated value.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function toIntValue($value)
    {
        if (is_numeric($value) && (float) $value == (int) $value) {
            return (int) $value;
        }
        return $value;
    }

    /**
     * Casts only numeric values, so a locale-formatted price like "12,50" or "1,299.00" is
     * sent unchanged and the engine rejects it instead of recording 12.0 or 1.0.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function toFloatValue($value)
    {
        if (is_numeric($value)) {
            return (float) $value;
        }
        return $value;
    }

    /**
     * @param mixed $item
     * @return mixed
     */
    private static function normalizePurchaseItem($item)
    {
        if (!is_array($item)) {
            return $item;
        }
        if (isset($item['productId'])) {
            $item['productId'] = self::toStringValue($item['productId']);
        }
        if (isset($item['vendorId'])) {
            $item['vendorId'] = self::toStringValue($item['vendorId']);
        }
        if (isset($item['quantity'])) {
            $item['quantity'] = self::toIntValue($item['quantity']);
        }
        if (isset($item['unitPrice'])) {
            $item['unitPrice'] = self::toFloatValue($item['unitPrice']);
        }
        return $item;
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

/**
 * Thrown synchronously when a request body cannot be JSON encoded, for example a string
 * that is not valid UTF-8, or when a header value is invalid, for example an API key that ends
 * in a newline. Nothing is sent. The Guzzle exception is the previous one.
 */
class InvalidRequestException extends TopsortException
{
    /**
     * The previous message is not appended: for a header error it quotes the header value,
     * API key included. The message already carries the JSON encoding error text.
     *
     * @return \string
     */
    public function __toString()
    {
        return __CLASS__ . " {$this->message}";
    }
}
