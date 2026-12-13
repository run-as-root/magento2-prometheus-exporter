<?php
declare(strict_types=1);

/**
 * Copyright © Visionet Systems, Inc. All rights reserved.
 */

namespace RunAsRoot\PrometheusExporter\Test\Unit\NewRelicApi;

use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use RunAsRoot\NewRelicApi\Http\RequestFactory;

final class RequestFactoryTest extends TestCase
{
    private const METHOD_POST = 'POST';

    /** @var RequestFactory */
    private RequestFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new RequestFactory();
    }

    public function test_create_post_request_returns_request(): void
    {
        $this->assertInstanceOf(Request::class, $this->factory->createPostRequest('https://example.com'));
    }

    public function test_create_post_request_uses_method_post(): void
    {
        $this->assertEquals(
            self::METHOD_POST,
            $this->factory->createPostRequest('https://example.com')->getMethod()
        );
    }

    public function test_create_get_request_returns_request(): void
    {
        $this->assertInstanceOf(Request::class, $this->factory->createGetRequest('https://example.com'));
    }
}
