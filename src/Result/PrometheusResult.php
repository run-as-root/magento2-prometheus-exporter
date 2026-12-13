<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Result;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\Response\HttpInterface as HttpResponseInterface;
use Magento\Framework\Controller\Result\Raw;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Api\MetricRepositoryInterface;
use RunAsRoot\PrometheusExporter\Data\Config;
use RunAsRoot\PrometheusExporter\Metric\MetricAggregatorPool;

class PrometheusResult extends Raw
{
    private const HELP_ESCAPES = ['\\' => '\\\\', "\n" => '\n'];
    private const LABEL_ESCAPES = self::HELP_ESCAPES + ['"' => '\"'];

    private $metricRepository;
    private $searchCriteriaBuilder;
    private $metricAggregatorPool;
    private $config;
    private $sortOrderBuilder;

    public function __construct(
        MetricAggregatorPool $metricAggregatorPool,
        MetricRepositoryInterface $metricRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        Config $config,
        ?SortOrderBuilder $sortOrderBuilder = null,
    ) {
        $this->metricRepository = $metricRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->metricAggregatorPool = $metricAggregatorPool;
        $this->config = $config;
        $this->sortOrderBuilder = $sortOrderBuilder ?? ObjectManager::getInstance()->get(SortOrderBuilder::class);
    }

    protected function render(HttpResponseInterface $response)
    {
        parent::render($response);

        $formattedMetrics = $this->collectMetrics();
        $this->setContents($formattedMetrics);

        $response->setBody($this->contents);
        $response->setNoCacheHeaders();
        $response->setHeader('Content-Type', 'text/plain; charset=UTF-8', true);
        $this->setHeader('Content-Type', 'text/plain; charset=UTF-8', true);

        return $this;
    }

    protected function collectMetrics(): string
    {
        $searchCriteria = $this->searchCriteriaBuilder->create();
        $searchCriteria->setSortOrders([
            $this->sortOrderBuilder->setField('code')->setDirection(SortOrder::SORT_ASC)->create(),
        ]);

        /** @var MetricInterface[] $metrics */
        $metrics = $this->metricRepository->getList($searchCriteria)->getItems();

        $output = '';
        $enabledMetrics = $this->config->getMetricsStatus();
        $metadataWritten = [];

        foreach ($metrics as $metric) {
            $code = $metric->getCode();
            if (!\in_array($code, $enabledMetrics, true)) {
                continue;
            }

            if (!isset($metadataWritten[$code])) {
                $aggregator = $this->metricAggregatorPool->getByCode($code);
                if (null === $aggregator) {
                    continue;
                }

                $help = strtr($aggregator->getHelp(), self::HELP_ESCAPES);
                $type = $aggregator->getType();
                $output .= "# HELP $code $help\n# TYPE $code $type\n";
                $metadataWritten[$code] = true;
            }

            $labels = [];
            foreach ($metric->getLabels() as $name => $value) {
                $labels[] = \sprintf('%s="%s"', $name, strtr((string) $value, self::LABEL_ESCAPES));
            }

            $output .= \sprintf("%s{%s} %s\n", $code, implode(',', $labels), $metric->getValue());
        }

        return $output;
    }
}
