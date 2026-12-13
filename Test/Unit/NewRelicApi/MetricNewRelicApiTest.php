<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Test\Unit\NewRelicApi;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RunAsRoot\NewRelicApi\Api\Metric\MetricV1Api;
use RunAsRoot\NewRelicApi\Config\ClientConfig;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Data\NewRelicConfig;
use RunAsRoot\PrometheusExporter\Exception\PostMetricException;
use RunAsRoot\PrometheusExporter\Mapper\PostMetricRequest\PostMetricRequestMapper;
use RunAsRoot\PrometheusExporter\NewRelicApi\Metric\MetricNewRelicApi;

final class MetricNewRelicApiTest extends TestCase
{
    private ClientConfig $config;
    private MockHandler $handler;
    private MetricNewRelicApi $api;

    protected function setUp(): void
    {
        $this->config = new ClientConfig();
        $this->config->setServiceUrl('https://metrics.example.com/metric');
        $this->config->setApiKey('test-key');
        $this->handler = new MockHandler();
        $shop = $this->createStub(NewRelicConfig::class);
        $shop->method('getInstanceName')->willReturn('shop');
        $this->api = new MetricNewRelicApi(
            new MetricV1Api($this->config, new Client(['handler' => $this->handler])),
            new PostMetricRequestMapper($shop),
        );
    }

    public function test_it_posts_a_batch_with_labels_and_instance_name(): void
    {
        $this->handler->append(new Response(202, [], '{"requestId":"received"}'));
        $response = $this->api->post([
            $this->metric('orders', '0', ['store' => 'de']),
            $this->metric('amount', '11.25'),
        ]);
        self::assertSame('received', $response->getRequestId());
        $body = (string) $this->handler->getLastRequest()->getBody();
        $metrics = json_decode($body, true, 512, JSON_THROW_ON_ERROR)[0]['metrics'];
        self::assertCount(2, $metrics);
        self::assertSame('orders', $metrics[0]['name']);
        self::assertSame('gauge', $metrics[0]['type']);
        self::assertSame(0, $metrics[0]['value']);
        self::assertIsInt($metrics[0]['timestamp']);
        self::assertSame(['store' => 'de', 'instanceName' => 'shop'], $metrics[0]['attributes']);
        self::assertSame(11.25, $metrics[1]['value']);
        self::assertSame(['instanceName' => 'shop'], $metrics[1]['attributes']);
    }

    public function test_it_reports_an_invalid_override_to_cron_without_sending(): void
    {
        $this->config->setServiceUrl('http://metrics.example.com/metric');
        $this->expectException(PostMetricException::class);
        $this->expectExceptionMessage('HTTPS');
        $this->api->post([$this->metric('orders', '1')]);
    }

    public function test_it_reports_http_status_without_logging_the_response_body(): void
    {
        $this->handler->append(new Response(403, [], 'Rejected key test-key'));
        try {
            $this->api->post([$this->metric('orders', '1')]);
            self::fail('Expected an HTTP failure');
        } catch (PostMetricException $exception) {
            self::assertStringContainsString('403', $exception->getMessage());
            self::assertStringNotContainsString('test-key', $exception->getMessage());
        }
    }

    public function test_it_reports_a_transport_failure_to_cron_without_logging_the_key(): void
    {
        $failure = new TransferException('Failed with test-key');
        $this->handler->append($failure);
        try {
            $this->api->post([$this->metric('orders', '1')]);
            self::fail('Expected a failed submission');
        } catch (PostMetricException $exception) {
            self::assertSame($failure, $exception->getPrevious());
            self::assertStringNotContainsString('test-key', $exception->getMessage());
        }
    }

    public function test_it_reports_malformed_responses_to_cron(): void
    {
        $this->handler->append(new Response(202, [], 'invalid'));
        $this->expectException(PostMetricException::class);
        $this->expectExceptionMessage('Invalid response');
        $this->api->post([$this->metric('orders', '1')]);
    }

    public function test_it_reports_a_non_finite_metric_to_cron_before_sending(): void
    {
        $this->expectException(PostMetricException::class);
        $this->expectExceptionMessage('JSON');
        $this->api->post([$this->metric('orders', '1e500')]);
    }

    private function metric(string $name, string $value, array $labels = []): MetricInterface
    {
        $metric = $this->createStub(MetricInterface::class);
        $metric->method('getCode')->willReturn($name);
        $metric->method('getValue')->willReturn($value);
        $metric->method('getLabels')->willReturn($labels);

        return $metric;
    }
}
