<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Api;

interface MetricAggregatorInterface
{
    /**
     * The aggregate function is responsible for collecting data and update the metric records. You can just
     * use the \RunAsRoot\PrometheusExporter\Service\UpdateMetricService to update a new
     * metric record in the database.
     */
    public function aggregate(): bool;

    /**
     * The metric code is the name of the specific metric.
     * Have a look at the link below to find detailed
     * information about naming conventions.
     *
     * @see https://prometheus.io/docs/practices/naming/
     */
    public function getCode(): string;

    /**
     * Return the raw UTF-8 description for the Prometheus HELP line.
     *
     * The renderer escapes backslashes and line feeds.
     *
     * @see https://prometheus.io/docs/instrumenting/exposition_formats/
     */
    public function getHelp(): string;

    /**
     * Prometheus expects a metric type to be set on each metric.
     * Type can only be one of the following:
     * gauge, counter, summary, histogram, untyped.
     *
     * @see https://prometheus.io/docs/concepts/metric_types/
     */
    public function getType(): string;
}
