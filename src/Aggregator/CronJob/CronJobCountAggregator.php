<?php

declare(strict_types=1);

namespace RunAsRoot\PrometheusExporter\Aggregator\CronJob;

use Magento\Cron\Model\ResourceModel\Schedule\Collection;
use Magento\Cron\Model\ResourceModel\Schedule\CollectionFactory;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\ObjectManager;
use RunAsRoot\PrometheusExporter\Api\MetricAggregatorInterface;
use RunAsRoot\PrometheusExporter\Api\MetricRepositoryInterface;
use RunAsRoot\PrometheusExporter\Service\UpdateMetricService;
use RunAsRoot\PrometheusExporter\Service\UpdateMetricServiceInterface;
use Zend_Db_Statement_Exception;

class CronJobCountAggregator implements MetricAggregatorInterface
{
    private const METRIC_CODE = 'magento_cronjob_count_total';

    private UpdateMetricService $updateMetricService;
    private CollectionFactory $cronCollectionFactory;
    private MetricRepositoryInterface $metricRepository;
    private SearchCriteriaBuilder $searchCriteriaBuilder;

    public function __construct(
        UpdateMetricServiceInterface $updateMetricService,
        CollectionFactory $cronCollectionFactory,
        ?MetricRepositoryInterface $metricRepository = null,
        ?SearchCriteriaBuilder $searchCriteriaBuilder = null
    ) {
        $this->updateMetricService   = $updateMetricService;
        $this->cronCollectionFactory = $cronCollectionFactory;
        $this->metricRepository      = $metricRepository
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
                             ->addFieldToSelect([ 'status', 'job_code' ])
                             ->addExpressionFieldToSelect('count', 'COUNT(job_code)', [ 'job_code', 'status' ])
                             ->getSelect()
                             ->group([ 'job_code', 'status' ]);

        $reportedSeries = [];

        try {
            foreach ($collection->getConnection()->query($select)->fetchAll() as $item) {
                $labels = [
                    'status'   => $item['status'],
                    'job_code' => $item['job_code'],
                ];

                $this->updateMetricService->update($this->getCode(), (string)$item['count'], $labels);
                $reportedSeries[json_encode($labels)] = true;
            }
        } catch (Zend_Db_Statement_Exception $e) {
            // @todo Log this exception
            return false;
        }

        $this->resetVanishedSeries($reportedSeries);

        return true;
    }

    /**
     * The GROUP BY only returns pairs that still have rows in cron_schedule, so a pair that is gone (a job that
     * stopped running, a failed run removed by the history cleanup) would otherwise keep its last count forever.
     */
    private function resetVanishedSeries(array $reportedSeries): void
    {
        $searchCriteria = $this->searchCriteriaBuilder->addFilter('code', self::METRIC_CODE)->create();

        foreach ($this->metricRepository->getList($searchCriteria)->getItems() as $metric) {
            $labels = $metric->getLabels();

            if ($metric->getValue() === '0' || isset($reportedSeries[json_encode($labels)])) {
                continue;
            }

            $this->updateMetricService->update(self::METRIC_CODE, '0', $labels);
        }
    }
}
