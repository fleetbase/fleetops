<?php

namespace Fleetbase\FleetOps\Support\Geocoding;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * An HTTP client that adds one query parameter to every request, for hosted
 * geocoding servers that want an API key the geocoder-php provider itself has
 * no setting for.
 */
class QueryParameterClient implements ClientInterface
{
    public function __construct(protected ClientInterface $client, protected string $parameter, protected string $value)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->client->sendRequest($request->withUri(Uri::withQueryValue($request->getUri(), $this->parameter, $this->value)));
    }
}
