<?php

declare(strict_types=1);

/**
 * Copyright © Visionet Systems, Inc. All rights reserved.
 */

namespace RunAsRoot\NewRelicApi\Api\Metric;

use RunAsRoot\NewRelicApi\Api\AbstractV1Api;
use RunAsRoot\NewRelicApi\Exception\DeserializationFailedException;
use RunAsRoot\NewRelicApi\Request\Metric\MetricPostRequest;
use RunAsRoot\NewRelicApi\Response\Metric\MetricPostResponse;

class MetricV1Api extends AbstractV1Api implements MetricV1ApiInterface
{
    public function post(MetricPostRequest $request): MetricPostResponse
    {
        $body = $this->serializer?->serialize([$request], 'json', [
            'ignored_attributes' => ['headers'],
            'skip_null_values' => true,
            'preserve_empty_objects' => true,
        ]) ?? json_encode([$request], JSON_THROW_ON_ERROR);

        $httpRequest = $this->createHttpPostRequest('/v1', $request->getHeaders(), $body);
        $httpResponse = $this->sendRequest($httpRequest);

        try {
            $response = $this->decodeResponse((string) $httpResponse->getBody());
        } catch (\Exception $exception) {
            throw new DeserializationFailedException($httpRequest, $httpResponse, 'Error during deserialization', 0, $exception);
        }

        $response->setHttpRequest($httpRequest);
        $response->setHttpResponse($httpResponse);

        return $response;
    }

    private function decodeResponse(string $body): MetricPostResponse
    {
        if ('' === trim($body)) {
            return new MetricPostResponse();
        }

        if (null !== $this->serializer) {
            return $this->serializer->deserialize($body, MetricPostResponse::class, 'json');
        }

        $data = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        if (!$data instanceof \stdClass || (property_exists($data, 'requestId') && !\is_string($data->requestId))) {
            throw new \UnexpectedValueException('Invalid New Relic Metric API response.');
        }

        $response = new MetricPostResponse();
        $response->setRequestId($data->requestId ?? '');

        return $response;
    }
}
