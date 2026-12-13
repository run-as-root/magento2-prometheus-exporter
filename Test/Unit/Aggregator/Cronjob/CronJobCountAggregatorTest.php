<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Test\Unit\Aggregator\Cronjob;

use Magento\Cron\Model\ResourceModel\Schedule\Collection;
use Magento\Cron\Model\ResourceModel\Schedule\CollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchResults;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RunAsRoot\PrometheusExporter\Aggregator\CronJob\CronJobCountAggregator;
use RunAsRoot\PrometheusExporter\Api\Data\MetricInterface;
use RunAsRoot\PrometheusExporter\Api\MetricRepositoryInterface;
use RunAsRoot\PrometheusExporter\Service\UpdateMetricServiceInterface;
use Zend_Db_Statement_Exception;
use Zend_Db_Statement_Interface;

final class CronJobCountAggregatorTest extends TestCase
{
    private UpdateMetricServiceInterface&MockObject $updateMetricService;
    private MetricRepositoryInterface&MockObject $metricRepository;
    private SearchCriteriaBuilder&MockObject $searchCriteriaBuilder;
    private AdapterInterface&MockObject $connection;
    private Select $select;
    private CronJobCountAggregator $sut;

    /** @var MetricInterface[] */
    private array $storedMetrics = [];
    private array $writes = [];

    protected function setUp(): void
    {
        $this->updateMetricService = $this->createMock(UpdateMetricServiceInterface::class);
        $this->metricRepository = $this->createMock(MetricRepositoryInterface::class);
        $this->searchCriteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->select = $this->createMock(Select::class);
        $this->select->expects(self::once())->method('group')->with(['job_code', 'status'])->willReturnSelf();

        $collection = $this->createMock(Collection::class);
        $collection->method('removeAllFieldsFromSelect')->willReturnSelf();
        $collection->expects(self::once())->method('addFieldToSelect')->with(['status', 'job_code'])->willReturnSelf();
        $collection->expects(self::once())->method('addExpressionFieldToSelect')
            ->with('count', 'COUNT(job_code)', ['job_code', 'status'])
            ->willReturnSelf();
        $collection->method('getSelect')->willReturn($this->select);
        $collection->method('getConnection')->willReturn($this->connection);
        $collectionFactory = $this->createStub(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $this->sut = new CronJobCountAggregator(
            $this->updateMetricService,
            $collectionFactory,
            $this->metricRepository,
            $this->searchCriteriaBuilder,
        );
    }

    public function test_it_writes_a_count_for_each_job_and_status(): void
    {
        $first = ['status' => 'running', 'job_code' => 'catalog_product_alert'];
        $second = ['status' => 'success', 'job_code' => 'sales_clean_quotes'];
        $this->givenCronScheduleRows([$first + ['count' => 10], $second + ['count' => 20]]);
        $this->recordWrites();

        self::assertTrue($this->sut->aggregate());
        self::assertSame([[$first, '10'], [$second, '20']], $this->writes);
    }

    public function test_it_resets_a_series_whose_status_is_no_longer_in_cron_schedule(): void
    {
        $running = ['status' => 'running', 'job_code' => 'indexer_reindex_all_invalid'];
        $error = ['status' => 'error', 'job_code' => 'indexer_reindex_all_invalid'];
        $success = ['status' => 'success', 'job_code' => 'indexer_reindex_all_invalid'];
        $this->givenCronScheduleRows([$success + ['count' => 4]]);
        $this->storedMetrics = [
            $this->storedMetric($running, '1'),
            $this->storedMetric($error, '2'),
            $this->storedMetric($success, '3'),
            $this->storedMetric(['status' => 'missed', 'job_code' => 'sales_clean_quotes'], '0'),
        ];
        $this->recordWrites();

        self::assertTrue($this->sut->aggregate());
        self::assertSame([[$success, '4'], [$running, '0'], [$error, '0']], $this->writes);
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

    public function test_it_reports_a_failed_reset_and_attempts_the_remaining_resets(): void
    {
        $running = ['status' => 'running', 'job_code' => 'catalog_product_alert'];
        $error = ['status' => 'error', 'job_code' => 'catalog_product_alert'];
        $this->givenCronScheduleRows([]);
        $this->storedMetrics = [$this->storedMetric($running, '1'), $this->storedMetric($error, '2')];
        $this->recordWrites(failFor: $running);

        self::assertFalse($this->sut->aggregate());
        self::assertSame([[$running, '0'], [$error, '0']], $this->writes);
    }

    public function test_it_reports_a_failed_update_without_resetting_the_active_series(): void
    {
        $running = ['status' => 'running', 'job_code' => 'catalog_product_alert'];
        $success = ['status' => 'success', 'job_code' => 'catalog_product_alert'];
        $error = ['status' => 'error', 'job_code' => 'catalog_product_alert'];
        $this->givenCronScheduleRows([$running + ['count' => 2], $success + ['count' => 4]]);
        $this->storedMetrics = [$this->storedMetric($running, '1'), $this->storedMetric($error, '3')];
        $this->recordWrites(failFor: $running);

        self::assertFalse($this->sut->aggregate());
        self::assertSame([[$running, '2'], [$success, '4'], [$error, '0']], $this->writes);
    }

    public function test_it_keeps_the_stored_values_when_the_cron_schedule_query_fails(): void
    {
        $this->connection->expects(self::once())->method('query')->with($this->select)
            ->willThrowException(new Zend_Db_Statement_Exception('gone away'));
        $this->searchCriteriaBuilder->expects(self::never())->method('addFilter');
        $this->metricRepository->expects(self::never())->method('getList');
        $this->updateMetricService->expects(self::never())->method('update');

        self::assertFalse($this->sut->aggregate());
    }

    private function givenCronScheduleRows(array $rows): void
    {
        $statement = $this->createStub(Zend_Db_Statement_Interface::class);
        $statement->method('fetchAll')->willReturn($rows);
        $this->connection->expects(self::once())->method('query')->with($this->select)->willReturn($statement);

        $criteria = new SearchCriteria();
        $this->searchCriteriaBuilder->expects(self::once())->method('addFilter')
            ->with('code', 'magento_cronjob_count_total')
            ->willReturnSelf();
        $this->searchCriteriaBuilder->method('create')->willReturn($criteria);
        $this->metricRepository->expects(self::once())->method('getList')->with($criteria)
            ->willReturnCallback(fn () => (new SearchResults())->setItems($this->storedMetrics));
    }

    private function recordWrites(?array $failFor = null): void
    {
        $this->updateMetricService->expects(self::atLeastOnce())->method('update')
            ->with('magento_cronjob_count_total')
            ->willReturnCallback(function (string $code, string $value, array $labels) use ($failFor): bool {
                $this->writes[] = [$labels, $value];

                return $labels !== $failFor;
            });
    }

    private function storedMetric(array $labels, string $value): MetricInterface
    {
        $metric = $this->createStub(MetricInterface::class);
        $metric->method('getLabels')->willReturn($labels);
        $metric->method('getValue')->willReturn($value);

        return $metric;
    }
}
