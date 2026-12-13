<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\NewRelicApi\Metric;

use RunAsRoot\NewRelicApi\Response\Metric\MetricPostResponse;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Exception\PostMetricException;

interface MetricNewRelicApiInterface
{
    /**
     * @param MetricInterface[] $metrics
     *
     * @throws PostMetricException
     */
    public function post(array $metrics): MetricPostResponse;
}
