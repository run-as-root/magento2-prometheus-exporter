<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Test\Unit\NewRelicApi;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RunAsRoot\NewRelicApi\Api\Metric\MetricV1Api;
use RunAsRoot\NewRelicApi\Config\ClientConfig;
use RunAsRoot\NewRelicApi\Exception\DeserializationFailedException;
use RunAsRoot\NewRelicApi\Request\Metric\Data\MetricTypes\CountMetric;
use RunAsRoot\NewRelicApi\Request\Metric\Data\MetricTypes\GaugeMetric;
use RunAsRoot\NewRelicApi\Request\Metric\Data\MetricTypes\SummaryMetric;
use RunAsRoot\NewRelicApi\Request\Metric\Data\MetricTypes\Value\SummaryMetricValue;
use RunAsRoot\NewRelicApi\Request\Metric\MetricPostRequest;
use RunAsRoot\NewRelicApi\Response\Metric\MetricPostResponse;

final class MetricV1ApiTest extends TestCase
{
    private ClientConfig $config;

    protected function setUp(): void
    {
        $defaults = simplexml_load_file(__DIR__ . '/../../../src/etc/config.xml');
        $this->config = new ClientConfig();
        $this->config->setServiceUrl((string) $defaults->default->newrelic_configuration->metric->api_url);
        $this->config->setApiKey('test-key');
    }

    public function test_it_posts_a_gauge_to_the_default_endpoint_and_reads_the_request_id(): void
    {
        $reply = new Response(202, [], file_get_contents(__DIR__ . '/_files/metric-request.json'));
        $response = $this->api($reply)->post($this->gaugeRequest());
        $httpRequest = $response->getHttpRequest();

        self::assertSame('POST', $httpRequest->getMethod());
        self::assertSame('https://metric-api.newrelic.com/metric/v1', (string) $httpRequest->getUri());
        self::assertSame('application/json', $httpRequest->getHeaderLine('Content-Type'));
        self::assertSame('test-key', $httpRequest->getHeaderLine('Api-Key'));
        self::assertJsonStringEqualsJsonFile(
            __DIR__ . '/_files/gauge-metric-request.json',
            (string) $httpRequest->getBody(),
        );
        self::assertSame('4e000000-0000-0000-0000-abcd12345678', $response->getRequestId());
        self::assertSame($reply, $response->getHttpResponse());
    }

    public function test_it_preserves_custom_https_paths_and_allows_an_empty_success_response(): void
    {
        $this->config->setServiceUrl('https://metrics.example.com:8443/ingest/metric/');
        $response = $this->api(new Response(204))->post($this->gaugeRequest());

        self::assertSame(
            'https://metrics.example.com:8443/ingest/metric/v1',
            (string) $response->getHttpRequest()->getUri(),
        );
        self::assertSame('', $response->getRequestId());
    }

    public function test_it_serializes_count_intervals_and_typed_attributes(): void
    {
        $count = new CountMetric();
        $count->setName('cache.miss');
        $count->setValue(15);
        $count->setIntervalMs(10000);
        $count->setTimestamp(1630557133);
        $count->addAttribute('status', true);
        $count->addAttribute('cache.name', 'mycache');
        $request = new MetricPostRequest();
        $request->addMetric($count);

        $response = $this->api(new Response(202, [], '{}'))->post($request);
        self::assertJsonStringEqualsJsonFile(
            __DIR__ . '/_files/count-metric-request.json',
            (string) $response->getHttpRequest()->getBody(),
        );
    }

    public function test_it_serializes_summary_statistics_and_intervals(): void
    {
        $value = new SummaryMetricValue();
        $value->setCount(23);
        $value->setSum(0.0046158);
        $value->setMin(0.0005358);
        $value->setMax(0.0018549);
        $summary = new SummaryMetric();
        $summary->setName('service.response.duration');
        $summary->setIntervalMs(10000);
        $summary->setTimestamp(1630557133);
        $summary->setValue($value);
        $summary->setAttributes(['host.name' => 'app.name', 'state' => 'foo', 'status' => true]);
        $request = new MetricPostRequest();
        $request->addMetric($summary);

        $response = $this->api(new Response(202, [], '{}'))->post($request);
        self::assertJsonStringEqualsJsonFile(
            __DIR__ . '/_files/summary-metric-request.json',
            (string) $response->getHttpRequest()->getBody(),
        );
    }

    public function test_it_rejects_invalid_endpoints_before_sending_the_key(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('send');
        $api = new MetricV1Api($this->config, $client);

        $urls = [
            'http://metrics.example.com/metric',
            '/metric',
            'https:///metric',
            '',
            'https://user:pass@example.com',
            'https://metrics.example.com/metric?key=some-value',
            'https://metrics.example.com/metric#fragment',
        ];
        foreach ($urls as $url) {
            $this->config->setServiceUrl($url);
            try {
                $api->post($this->gaugeRequest());
                self::fail('Expected the endpoint to be rejected');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('HTTPS', $exception->getMessage());
                self::assertStringNotContainsString('test-key', $exception->getMessage());
                self::assertStringNotContainsString('user:pass', $exception->getMessage());
            }
        }
    }

    public function test_it_rejects_an_empty_api_key_before_sending(): void
    {
        $this->config->setApiKey(' ');
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('send');

        $this->expectException(\InvalidArgumentException::class);
        (new MetricV1Api($this->config, $client))->post($this->gaugeRequest());
    }

    public function test_it_does_not_forward_the_api_key_on_redirect(): void
    {
        $history = [];
        $handler = HandlerStack::create(new MockHandler([
            new Response(307, ['Location' => 'https://other.example.com/metric/v1']),
            new Response(202),
        ]));
        $handler->push(Middleware::history($history));
        $api = new MetricV1Api($this->config, new Client(['handler' => $handler]));

        $this->expectException(RequestException::class);
        try {
            $api->post($this->gaugeRequest());
        } finally {
            self::assertCount(1, $history);
        }
    }

    public function test_it_keeps_both_http_messages_when_the_response_is_malformed(): void
    {
        $reply = new Response(202, [], '[invalid]');
        try {
            $this->api($reply)->post($this->gaugeRequest());
            self::fail('Expected malformed JSON to be rejected');
        } catch (DeserializationFailedException $exception) {
            self::assertSame($reply, $exception->getHttpResponse());
            self::assertSame('POST', $exception->getHttpRequest()->getMethod());
            self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
        }
    }

    public function test_it_rejects_a_non_string_request_id(): void
    {
        $this->expectException(DeserializationFailedException::class);
        $this->api(new Response(202, [], '{"requestId":42}'))->post($this->gaugeRequest());
    }

    public function test_it_logs_only_the_status_when_debugging(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with('New Relic Metric API returned HTTP 202');
        $this->config->setIsDebugAllowed(true);
        $client = new Client(['handler' => new MockHandler([new Response(202, [], '{"requestId":"received"}')])]);

        (new MetricV1Api($this->config, $client, logger: $logger))->post($this->gaugeRequest());
    }

    public function test_it_still_accepts_an_explicit_serializer(): void
    {
        $serializer = new class {
            public function serialize(array $requests, string $format, array $context): string
            {
                return '[{"custom":true}]';
            }

            public function deserialize(string $body, string $class, string $format): MetricPostResponse
            {
                $response = new MetricPostResponse();
                $response->setRequestId($body);

                return $response;
            }
        };
        $client = new Client(['handler' => new MockHandler([new Response(202, [], 'custom-id')])]);
        $api = new MetricV1Api($this->config, $client, $serializer);
        $response = $api->post($this->gaugeRequest());

        self::assertSame('[{"custom":true}]', (string) $response->getHttpRequest()->getBody());
        self::assertSame('custom-id', $response->getRequestId());
    }

    public function test_it_propagates_transport_errors(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('send')->willThrowException(new TransferException());
        $this->expectException(TransferException::class);
        (new MetricV1Api($this->config, $client))->post($this->gaugeRequest());
    }

    private function api(Response $reply): MetricV1Api
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('send')->willReturn($reply);

        return new MetricV1Api($this->config, $client);
    }

    private function gaugeRequest(): MetricPostRequest
    {
        $metric = new GaugeMetric();
        $metric->setName('temperature');
        $metric->setValue(15);
        $metric->setTimestamp(1630557133);
        $metric->setAttributes(['city' => 'Poland', 'state' => 'Oregon']);
        $request = new MetricPostRequest();
        $request->addMetric($metric);

        return $request;
    }
}
