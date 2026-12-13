<?php

declare(strict_types=1);

/**
 * Copyright © Visionet Systems, Inc. All rights reserved.
 */

namespace RunAsRoot\NewRelicApi\Api;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RunAsRoot\NewRelicApi\Config\ClientConfig;
use RunAsRoot\NewRelicApi\Config\ClientConfigInterface;
use RunAsRoot\NewRelicApi\Http\RequestFactory;

abstract class AbstractV1Api
{
    protected ClientConfigInterface $clientConfig;
    protected ClientInterface $client;
    protected RequestFactory $requestFactory;

    /**
     * The optional serializer keeps existing integrations working without requiring Symfony in Magento DI.
     */
    public function __construct(
        ?ClientConfigInterface $clientConfig = null,
        ?ClientInterface $client = null,
        protected ?object $serializer = null,
        ?RequestFactory $requestFactory = null,
        protected ?LoggerInterface $logger = null,
    ) {
        if (null !== $serializer
            && (!\is_callable([$serializer, 'serialize']) || !\is_callable([$serializer, 'deserialize']))
        ) {
            throw new \InvalidArgumentException('A custom serializer must support serialize() and deserialize().');
        }

        $this->clientConfig = $clientConfig ?? new ClientConfig();
        $this->client = $client ?? new Client();
        $this->requestFactory = $requestFactory ?? new RequestFactory();
    }

    protected function createHttpPostRequest(string $path, array $headers = [], ?string $httpBody = null): Request
    {
        $url = (string) $this->clientConfig->getServiceUrl();
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL)
            || 'https' !== strtolower($parts['scheme'] ?? '')
            || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new \InvalidArgumentException('New Relic Metric API URL must be an absolute HTTPS base URL.');
        }

        $key = trim((string) $this->clientConfig->getApiKey());
        if ('' === $key || preg_match('/[\r\n]/', $key)) {
            throw new \InvalidArgumentException('New Relic requires a valid API key.');
        }

        $headers['Content-Type'] = 'application/json';
        $headers['Api-Key'] = $key;

        return $this->requestFactory->createPostRequest(rtrim($url, '/') . $path, $headers, $httpBody);
    }

    protected function sendRequest(Request $request): ResponseInterface
    {
        // A redirect could forward the custom Api-Key header to another endpoint.
        $response = $this->client->send($request, ['allow_redirects' => false, 'http_errors' => false]);
        $status = $response->getStatusCode();
        if ($this->clientConfig->isDebugAllowed()) {
            $this->logger?->info('New Relic Metric API returned HTTP ' . $status);
        }
        if ($status < 200 || $status >= 300) {
            throw new RequestException('New Relic Metric API returned HTTP ' . $status, $request, $response);
        }

        return $response;
    }
}
