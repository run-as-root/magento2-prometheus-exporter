<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\NewRelicApi\Metric;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use RunAsRoot\NewRelicApi\Api\Metric\MetricV1Api;
use RunAsRoot\NewRelicApi\Exception\ApiException;
use RunAsRoot\NewRelicApi\Exception\DeserializationFailedException;
use RunAsRoot\NewRelicApi\Response\Metric\MetricPostResponse;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Exception\PostMetricException;
use RunAsRoot\PrometheusExporter\Mapper\PostMetricRequest\PostMetricRequestMapper;

class MetricNewRelicApi implements MetricNewRelicApiInterface
{
    private MetricV1Api $api;
    private PostMetricRequestMapper $postMetricRequestMapper;

    public function __construct(
        MetricV1Api $api,
        PostMetricRequestMapper $postMetricRequestMapper
    ) {
        $this->api = $api;
        $this->postMetricRequestMapper = $postMetricRequestMapper;
    }

    /**
     * @param MetricInterface[] $metrics
     *
     * @throws PostMetricException
     */
    public function post(array $metrics): MetricPostResponse
    {
        try {
            return $this->api->post($this->postMetricRequestMapper->map($metrics));
        } catch (\InvalidArgumentException $e) {
            throw new PostMetricException('Check the New Relic HTTPS base URL and API key.', 0, $e);
        } catch (\JsonException $e) {
            throw new PostMetricException('Could not encode the New Relic metrics as JSON.', 0, $e);
        } catch (DeserializationFailedException $e) {
            throw new PostMetricException('Invalid response from the New Relic Metric API.', 0, $e);
        } catch (ApiException|GuzzleException $e) {
            // Cron logs this message. The original exception may include headers, URLs or response bodies.
            $status = $e instanceof RequestException ? $e->getResponse()?->getStatusCode() : null;
            $message = null === $status ? 'Could not send metrics to New Relic.' : 'New Relic returned HTTP ' . $status;

            throw new PostMetricException($message, 0, $e);
        }
    }
}
