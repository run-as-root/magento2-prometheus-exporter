<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Test\Unit\Aggregator\Cms;

use Magento\Cron\Model\ResourceModel\Schedule\Collection;
use Magento\Cron\Model\ResourceModel\Schedule\CollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\PrometheusExporter\Aggregator\CronJob\BrokenCronJobCountAggregator;
use RunAsRoot\PrometheusExporter\Aggregator\CronJob\CronJobCountAggregator;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Api\MetricRepositoryInterface;
use RunAsRoot\PrometheusExporter\Service\UpdateMetricService;
use Zend_Db_Select;
use Zend_Db_Statement_Exception;
use Zend_Db_Statement_Interface;

class CronJobCountAggregatorTest extends TestCase
{
    /** @var MockObject|UpdateMetricService */
    private $updateMetricService;

    /** @var MockObject|CollectionFactory */
    private $collectionFactory;

    /** @var MockObject|Collection */
    private $collection;

    /** @var MockObject|MetricRepositoryInterface */
    private $metricRepository;

    /** @var MockObject|SearchCriteriaBuilder */
    private $searchCriteriaBuilder;

    /** @var MetricInterface[] */
    private array $storedMetrics = [];

    /** @var CronJobCountAggregator */
    private $sut;

    public function setUp(): void
    {
        $this->updateMetricService = $this->createMock(UpdateMetricService::class);
        $this->collectionFactory   = $this->createMock(CollectionFactory::class);
        $this->collection          = $this->createMock(Collection::class);

        $this->metricRepository      = $this->createMock(MetricRepositoryInterface::class);
        $this->searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);

        $this->collectionFactory->method('create')->willReturn($this->collection);

        $searchCriteria = $this->createMock(SearchCriteriaInterface::class);
        $this->searchCriteriaBuilder->method('addFilter')
            ->with('code', 'magento_cronjob_count_total')
            ->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($searchCriteria);

        $this->metricRepository->method('getList')
            ->with($searchCriteria)
            ->willReturnCallback(function () {
                $searchResults = $this->createMock(SearchResultsInterface::class);
                $searchResults->method('getItems')->willReturn($this->storedMetrics);

                return $searchResults;
            });

        $this->sut = new CronJobCountAggregator(
            $this->updateMetricService,
            $this->collectionFactory,
            $this->metricRepository,
            $this->searchCriteriaBuilder
        );
    }

    public function testAggregate()
    {
        $select           = $this->createMock(Select::class);
        $zendDbSelect     = $this->createMock(Zend_Db_Select::class);
        $adapterInterface = $this->createMock(AdapterInterface::class);
        $zendDbStatment   = $this->createMock(Zend_Db_Statement_Interface::class);

        $this->collection
            ->method('removeAllFieldsFromSelect')
            ->willReturn($this->collection);

        $this->collection
            ->method('addFieldToSelect')
            ->with(...[['status', 'job_code']])
            ->willReturn($this->collection);

        $this->collection
            ->method('addExpressionFieldToSelect')
            ->with(...['count', 'COUNT(job_code)', ['job_code', 'status']])
            ->willReturn($this->collection);

        $this->collection
            ->method('getSelect')
            ->willReturn($select);

        $select
            ->method('group')
            ->with(...[['job_code', 'status']])
            ->willReturn($zendDbSelect);

        $this->collection
            ->method('getConnection')
            ->willReturn($adapterInterface);

        $adapterInterface
            ->method('query')
            ->with(...[$zendDbSelect])
            ->willReturn($zendDbStatment);

        $zendDbStatment
            ->method('fetchAll')
            ->willReturn(
                [
                    ['status' => 'nope', 'job_code' => 'some_code', 'count' => 10],
                    ['status' => 'yes', 'job_code' => 'some_other_code', 'count' => 20]
                ]
            );

        $labels1 = ['status' => 'nope', 'job_code' => 'some_code'];
        $labels2 = ['status' => 'yes', 'job_code' => 'some_other_code'];

        $callCount = 0;
        $this->updateMetricService
            ->expects($this->exactly(2))
            ->method('update')
            ->willReturnCallback(function (...$args) use (&$callCount, $labels1, $labels2) {
                $callCount++;
                if ($callCount === 1) {
                    $expected = ['magento_cronjob_count_total', '10', $labels1];
                    $this->assertEquals($expected, array_slice($args, 0, count($expected)));
                    return true;
                }
                if ($callCount === 2) {
                    $expected = ['magento_cronjob_count_total', '20', $labels2];
                    $this->assertEquals($expected, array_slice($args, 0, count($expected)));
                    return true;
                }
                return true;
            });

        $this->sut->aggregate();
    }

    public function test_it_resets_a_series_whose_status_is_no_longer_in_cron_schedule(): void
    {
        $this->givenCronScheduleRows([
            ['status' => 'success', 'job_code' => 'indexer_reindex_all_invalid', 'count' => 4],
        ]);

        $this->storedMetrics = [
            $this->storedMetric(['status' => 'running', 'job_code' => 'indexer_reindex_all_invalid'], '1'),
            $this->storedMetric(['status' => 'error', 'job_code' => 'indexer_reindex_all_invalid'], '2'),
            $this->storedMetric(['status' => 'success', 'job_code' => 'indexer_reindex_all_invalid'], '3'),
            $this->storedMetric(['status' => 'missed', 'job_code' => 'sales_clean_quotes'], '0'),
        ];

        $updates = [];
        $this->updateMetricService->method('update')
            ->willReturnCallback(function (string $code, string $value, array $labels) use (&$updates) {
                $updates[] = [$code, $value, $labels];

                return true;
            });

        self::assertTrue($this->sut->aggregate());

        self::assertSame(
            [
                [
                    'magento_cronjob_count_total',
                    '4',
                    ['status' => 'success', 'job_code' => 'indexer_reindex_all_invalid'],
                ],
                [
                    'magento_cronjob_count_total',
                    '0',
                    ['status' => 'running', 'job_code' => 'indexer_reindex_all_invalid'],
                ],
                [
                    'magento_cronjob_count_total',
                    '0',
                    ['status' => 'error', 'job_code' => 'indexer_reindex_all_invalid'],
                ],
            ],
            $updates
        );
    }

    public function test_it_resets_every_stored_series_once_cron_schedule_is_empty(): void
    {
        $this->givenCronScheduleRows([]);

        $this->storedMetrics = [
            $this->storedMetric(['status' => 'pending', 'job_code' => 'catalog_product_alert'], '5'),
        ];

        $this->updateMetricService->expects($this->once())
            ->method('update')
            ->with('magento_cronjob_count_total', '0', ['status' => 'pending', 'job_code' => 'catalog_product_alert'])
            ->willReturn(true);

        self::assertTrue($this->sut->aggregate());
    }

    public function test_it_keeps_the_stored_values_when_the_cron_schedule_query_fails(): void
    {
        $adapterInterface = $this->createMock(AdapterInterface::class);
        $adapterInterface->method('query')->willThrowException(new Zend_Db_Statement_Exception('gone away'));
        $this->stubCollectionSelect($adapterInterface);

        $this->metricRepository->expects($this->never())->method('getList');
        $this->updateMetricService->expects($this->never())->method('update');

        self::assertFalse($this->sut->aggregate());
    }

    private function givenCronScheduleRows(array $rows): void
    {
        $statement = $this->createMock(Zend_Db_Statement_Interface::class);
        $adapterInterface = $this->createMock(AdapterInterface::class);

        $statement->method('fetchAll')->willReturn($rows);
        $adapterInterface->method('query')->willReturn($statement);

        $this->stubCollectionSelect($adapterInterface);
    }

    private function stubCollectionSelect(AdapterInterface $adapterInterface): void
    {
        $select = $this->createMock(Select::class);
        $select->method('group')->willReturn($this->createMock(Zend_Db_Select::class));

        $this->collection->method('removeAllFieldsFromSelect')->willReturn($this->collection);
        $this->collection->method('addFieldToSelect')->willReturn($this->collection);
        $this->collection->method('addExpressionFieldToSelect')->willReturn($this->collection);
        $this->collection->method('getSelect')->willReturn($select);
        $this->collection->method('getConnection')->willReturn($adapterInterface);
    }

    private function storedMetric(array $labels, string $value): MetricInterface
    {
        $metric = $this->createMock(MetricInterface::class);
        $metric->method('getLabels')->willReturn($labels);
        $metric->method('getValue')->willReturn($value);

        return $metric;
    }
}
