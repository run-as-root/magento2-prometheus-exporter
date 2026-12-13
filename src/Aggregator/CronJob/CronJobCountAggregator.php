<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Aggregator\CronJob;

use Magento\Cron\Model\ResourceModel\Schedule\Collection;
use Magento\Cron\Model\ResourceModel\Schedule\CollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ObjectManager;
use RunAsRoot\PrometheusExporter\Api\MetricAggregatorInterface;
use RunAsRoot\PrometheusExporter\Api\MetricRepositoryInterface;
use RunAsRoot\PrometheusExporter\Service\UpdateMetricServiceInterface;

class CronJobCountAggregator implements MetricAggregatorInterface
{
    private const METRIC_CODE = 'magento_cronjob_count_total';

    private UpdateMetricServiceInterface $updateMetricService;
    private CollectionFactory $cronCollectionFactory;
    private MetricRepositoryInterface $metricRepository;
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    public function __construct(
        UpdateMetricServiceInterface $updateMetricService,
        CollectionFactory $cronCollectionFactory,
        ?MetricRepositoryInterface $metricRepository = null,
        ?SearchCriteriaBuilder $searchCriteriaBuilder = null
    ) {
        $this->updateMetricService = $updateMetricService;
        $this->cronCollectionFactory = $cronCollectionFactory;
        $this->metricRepository = $metricRepository
            ?? ObjectManager::getInstance()->get(MetricRepositoryInterface::class);
        $this->searchCriteriaBuilder = $searchCriteriaBuilder
            ?? ObjectManager::getInstance()->get(SearchCriteriaBuilder::class);
    }

    public function getCode(): string
    {
        return self::METRIC_CODE;
    }

    public function getHelp(): string
    {
        return 'Magento 2 CronJob Count.';
    }

    public function getType(): string
    {
        return 'gauge';
    }

    public function aggregate(): bool
    {
        /** @var Collection $collection */
        $collection = $this->cronCollectionFactory->create();
        $select = $collection->removeAllFieldsFromSelect()
                             ->addFieldToSelect(['status', 'job_code'])
                             ->addExpressionFieldToSelect('count', 'COUNT(job_code)', ['job_code', 'status'])
                             ->getSelect()
                             ->group(['job_code', 'status']);

        $reportedSeries = [];
        $updatesSucceeded = true;

        try {
            foreach ($collection->getConnection()->query($select)->fetchAll() as $item) {
                $labels = [
                    'status' => $item['status'],
                    'job_code' => $item['job_code'],
                ];

                // A failed write does not mean the series disappeared from the schedule.
                $reportedSeries[json_encode($labels)] = true;
                if (!$this->updateMetricService->update(self::METRIC_CODE, (string) $item['count'], $labels)) {
                    $updatesSucceeded = false;
                }
            }
        } catch (\Zend_Db_Statement_Exception $e) {
            // @todo Log this exception
            return false;
        }

        $resetsSucceeded = $this->resetVanishedSeries($reportedSeries);

        return $updatesSucceeded && $resetsSucceeded;
    }

    /**
     * The GROUP BY only returns pairs that still have rows in cron_schedule, so a pair that is gone (a job that
     * stopped running, a failed run removed by the history cleanup) would otherwise keep its last count forever.
     */
    private function resetVanishedSeries(array $reportedSeries): bool
    {
        $searchCriteria = $this->searchCriteriaBuilder->addFilter('code', self::METRIC_CODE)->create();
        $resetsSucceeded = true;

        foreach ($this->metricRepository->getList($searchCriteria)->getItems() as $metric) {
            $labels = $metric->getLabels();

            if ('0' === $metric->getValue() || isset($reportedSeries[json_encode($labels)])) {
                continue;
            }

            if (!$this->updateMetricService->update(self::METRIC_CODE, '0', $labels)) {
                $resetsSucceeded = false;
            }
        }

        return $resetsSucceeded;
    }
}
