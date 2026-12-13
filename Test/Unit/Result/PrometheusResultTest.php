<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Test\Unit\Result;

use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchResults;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\App\Response\Http;
use PHPUnit\Framework\TestCase;
use RunAsRoot\PrometheusExporter\Aggregator\Cache\CacheFlushCountAggregator;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Api\MetricAggregatorInterface;
use RunAsRoot\PrometheusExporter\Api\MetricRepositoryInterface;
use RunAsRoot\PrometheusExporter\Data\Config;
use RunAsRoot\PrometheusExporter\Metric\MetricAggregatorPool;
use RunAsRoot\PrometheusExporter\Result\PrometheusResult;

final class PrometheusResultTest extends TestCase
{
    public function test_it_escapes_the_namespace_in_cache_flush_help(): void
    {
        $output = $this->render(new CacheFlushCountAggregator(), []);
        $escapedMethod = <<<'HELP'
            Magento\\Framework\\App\\Cache\\Manager::flush
            HELP;

        self::assertStringContainsString($escapedMethod, $output);
        self::assertStringEndsWith("magento_cache_flush_count_total{} 7\n", $output);
    }

    public function test_it_escapes_help_and_labels_once_and_writes_one_header_per_family(): void
    {
        $collector = $this->createStub(MetricAggregatorInterface::class);
        $collector->method('getCode')->willReturn('shop_jobs');
        $collector->method('getType')->willReturn('gauge');
        $collector->method('getHelp')->willReturn("Jobs in \"fast\" queues\nPath: C:\\new");

        $output = $this->render(
            $collector,
            ['title' => "Fast \"A\"\\B\nMünchen", 'store_id' => 42],
            ['title' => 'Literal \n', 'store_id' => 0],
        );

        $expected = <<<'TEXT'
            # HELP shop_jobs Jobs in "fast" queues\nPath: C:\\new
            # TYPE shop_jobs gauge
            shop_jobs{title="Fast \"A\"\\B\nMünchen",store_id="42"} 7
            shop_jobs{title="Literal \\n",store_id="0"} 7
            TEXT;

        self::assertSame($expected . "\n", $output);
    }

    private function render(MetricAggregatorInterface $collector, array ...$labelSets): string
    {
        $metrics = [];
        foreach ($labelSets as $labels) {
            $metric = $this->createStub(MetricInterface::class);
            $metric->method('getCode')->willReturn($collector->getCode());
            $metric->method('getLabels')->willReturn($labels);
            $metric->method('getValue')->willReturn('7');
            $metrics[] = $metric;
        }

        $repository = $this->createStub(MetricRepositoryInterface::class);
        $repository->method('getList')->willReturn((new SearchResults())->setItems($metrics));
        $criteria = $this->createStub(SearchCriteriaBuilder::class);
        $criteria->method('create')->willReturn(new SearchCriteria());
        $sort = $this->createStub(SortOrderBuilder::class);
        $sort->method('setField')->willReturnSelf();
        $sort->method('setDirection')->willReturnSelf();
        $sort->method('create')->willReturn(new SortOrder());
        $config = $this->createStub(Config::class);
        $config->method('getMetricsStatus')->willReturn([$collector->getCode()]);

        $result = new PrometheusResult(new MetricAggregatorPool([$collector]), $repository, $criteria, $config, $sort);
        $response = $this->createPartialMock(Http::class, ['setNoCacheHeaders']);
        $response->expects(self::once())->method('setNoCacheHeaders');
        $result->renderResult($response);

        return $response->getBody();
    }
}
