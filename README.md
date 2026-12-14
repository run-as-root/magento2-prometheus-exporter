# Prometheus Exporter for Magento 2

<p>
  <picture>
    <source media="(prefers-reduced-motion: no-preference)" srcset="docs/images/prometheus-hero.svg">
    <img src="docs/images/prometheus-hero.png" alt="A GET request to /metrics lights up a chart beside the Prometheus flame" width="1280">
  </picture>
</p>

[![CI](https://github.com/run-as-root/magento2-prometheus-exporter/actions/workflows/ci.yml/badge.svg)](https://github.com/run-as-root/magento2-prometheus-exporter/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/run-as-root/magento2-prometheus-exporter?label=Packagist)](https://packagist.org/packages/run-as-root/magento2-prometheus-exporter)

Track indexer backlogs, cron failures and orders by store in Prometheus. Magento cron collects the data in the background. Each request to `/metrics` reads the last saved values, so scraping more often doesn't repeat the order queries.

[Install](#installation) · [Configure Prometheus](#prometheus-setup) · [Screenshots](#screenshots) · [Metric reference](docs/metrics/available-metrics.md) · [Troubleshooting](#troubleshooting) · [Changelog](CHANGELOG.md)

## Installation

Use PHP 8.2 or newer in the PHP 8 series and a compatible Magento installation with cron running. [CI](.github/workflows/ci.yml) tests Magento Open Source 2.4.7, 2.4.8 and 2.4.9.

Run these commands from the Magento project root.

```sh
composer require run-as-root/magento2-prometheus-exporter
bin/magento module:enable RunAsRoot_PrometheusExporter
bin/magento setup:upgrade
bin/magento cache:clean
```

Include `bin/magento setup:di:compile` in your production deployment. If you're upgrading from 4.3.0 or earlier, [check the authorization change](#upgrading-from-430-or-earlier) before the next scrape.

## Prometheus setup

### Authentication setup

The storefront route exposes order amounts, customer counts and operational details. **Bearer authentication is on by default.** Until you save a token, every request to `/metrics` returns HTTP 401.

1. In Magento Admin, open **Stores → Configuration → run_as_root → Prometheus Metric Configuration**.
2. Under **Security Settings for the Prometheus Scrape Config**, leave **Enable token authorization** set to **Yes**. Click **Generate** and save the configuration.
3. Make the token available to Prometheus through your secret manager. The example below mounts the token at `/run/secrets/magento_metrics_token`. Supply only the token value, without the `Bearer` prefix.

Under **Enable/Disable Metric → Metric Status**, select which [metrics](docs/metrics/available-metrics.md) to expose. All registered collectors are enabled until you configure a selection.

### Scrape configuration

Add this job to the `scrape_configs` section of [prometheus.yml](https://prometheus.io/docs/prometheus/latest/configuration/configuration/). Replace `shop.example.com` with the storefront host. For stores served under a subdirectory, include it in `metrics_path`.

```yaml
scrape_configs:
  - job_name: magento
    scheme: https
    metrics_path: /metrics
    scrape_interval: 1m
    scrape_timeout: 15s
    authorization:
      type: Bearer
      credentials_file: /run/secrets/magento_metrics_token
    static_configs:
      - targets: ['shop.example.com']
```

Run `promtool check config prometheus.yml` before reloading Prometheus. Check that the **magento** target is up, then try these queries.

| What to check | PromQL |
| --- | --- |
| Did the last scrape succeed? | `up{job="magento"}` |
| Which scheduled indexers have work pending? | `magento_indexer_backlog_count_total{job="magento"} > 0` |
| How many orders are processing in each store? | `sum by (instance, store_code) (magento_orders_count_total{job="magento", state="processing"})` |

A successful scrape proves that the endpoint responded. Check Magento cron separately if the values stop changing.

## Screenshots

<details open>
<summary>View the token setup, the scrape target and order states in Prometheus</summary>

### Token in Magento Admin

![Prometheus Metric Configuration in Magento Admin with the metric selection, token authorization enabled, a saved token and the Generate button](docs/images/admin-configuration.png)

### Scrape target

![Prometheus target health page showing the magento job’s /metrics endpoint as up](docs/images/prometheus-target-up.png)

### Orders by state

![Prometheus graph of sum by (state) (magento_orders_count_total): new orders drop in steps while processing and complete orders rise](docs/images/prometheus-orders-by-state.png)

</details>

The screenshots show Magento Open Source 2.4.9 and Prometheus 3.5 with synthetic demo orders. The graph covers five minutes in which demo orders were invoiced, shipped or canceled in batches, with the order collector forced after each batch.

## Collection and CLI

The [aggregation job](src/etc/crontab.xml) runs every minute in the `run_as_root_prometheus_metrics_aggregator` cron group. The four order and item gauges scan the sales tables and wait at least five minutes between successful runs. The cache flush counter updates [when a flush occurs](src/Plugin/Cache/ManagerPlugin.php).

```sh
# Run enabled collectors that are due
bin/magento run_as_root:metric:collect

# Inspect the stored codes, labels and values
bin/magento run_as_root:metric:list

# Force one enabled collector to run, even during its waiting period
bin/magento run_as_root:metric:collect --only=magento_orders_count_total
```

The five-minute interval uses the Magento cache. A cache clean leaves the interval in place. A full cache flush clears it. On large stores, use `--only` sparingly.

## New Relic (optional)

To push stored metrics to New Relic, open **Stores → Configuration → run_as_root → NewRelic Metric Configuration**. Enable both the metric integration and its cron job. Enter your [New Relic license key](https://docs.newrelic.com/docs/data-apis/ingest-apis/metric-api/report-metrics-metric-api/) in **Insight API Key**, choose the metrics to send and set a distinct instance name for each shop. The default schedule runs every two minutes.

The default base URL is `https://metric-api.newrelic.com/metric`. For another region or a proxy, set `newrelic_configuration/metric/api_url` in your deployment configuration to the final HTTPS base URL. The client appends `/v1` and rejects redirects.

## Troubleshooting

| Symptom | What to check |
| --- | --- |
| HTTP 401 | Use the token from this module's configuration. Check the store scope and whether the web server forwards the `Authorization` header. Magento integration tokens won't work. |
| Target is up but values are missing | Check **Metric Status**, run the collector and inspect `run_as_root:metric:list`. Some series only appear after the first matching event or record. |
| Old values keep appearing | Check `rar_prometheus_aggregate_metrics` in Magento's cron schedule and search `var/log/system.log` for `AggregateMetricsCron`. Allow five minutes for order metrics. |
| Collection is slow | Disable unused collectors, especially the order and item queries on large sales tables. Changing the Prometheus scrape interval only changes how often Prometheus reads the results. |

### Upgrading from 4.3.0 or earlier

Starting with 4.4.0, `setup:upgrade` [removes stored opt-outs once](src/Setup/Patch/Data/ResetDisabledTokenAuthorizationDataPatch.php) across all scopes and logs a warning if it removes any. Existing tokens and enabled settings remain in place. Deployment overrides in `app/etc/config.php`, `app/etc/env.php` and `CONFIG__` environment variables still apply.

[Configure the token](#authentication-setup) before resuming scrapes. On each store domain, verify that an anonymous request returns HTTP 401.

```sh
curl -i https://shop.example.com/metrics
```

Only disable authorization if another control, such as a firewall allow-list, limits access to the monitoring service. Otherwise anyone who can reach the storefront can read the metrics. To check a deployment override, run `bin/magento config:show metric_configuration/security/enable_token` with the relevant `--scope` and `--scope-code`.

## Custom metrics

Implement [MetricAggregatorInterface](src/Api/MetricAggregatorInterface.php) in your own module. Define the code, HELP text and type in `getCode()`, `getHelp()` and `getType()`. In `aggregate(): bool`, return the result of `$this->updateMetricService->update($this->getCode(), (string) $value, $labels)`. See the [product count collector](src/Aggregator/Product/ProductCountAggregator.php) for a working example.

Register your class in your module's `etc/di.xml` alongside the [built-in collectors](src/etc/di.xml).

```xml
<type name="RunAsRoot\PrometheusExporter\Metric\MetricAggregatorPool">
    <arguments>
        <argument name="items" xsi:type="array">
            <item name="VendorPendingJobs" xsi:type="object">Vendor\Module\Aggregator\PendingJobs</item>
        </argument>
    </arguments>
</type>
```

For an expensive query, implement [IntervalAwareMetricAggregatorInterface](src/Api/IntervalAwareMetricAggregatorInterface.php). For an event counter, pair a [metadata collector](src/Aggregator/Cache/CacheFlushCountAggregator.php) with a plugin that calls [increment()](src/Service/UpdateMetricService.php). Enable your new metric if the store has a saved selection.

## Contributing

Run the unit tests from a Magento development installation with the module installed. Magento's bootstrap provides the generated factories used by the tests. Adjust the test path if you use a local checkout.

```sh
vendor/bin/phpunit --bootstrap dev/tests/unit/framework/bootstrap.php \
  vendor/run-as-root/magento2-prometheus-exporter/Test/Unit
```

[CI](.github/workflows/ci.yml) also runs compilation, integration tests and coding standards checks. Include tests and update the [metric reference](docs/metrics/available-metrics.md) when adding a collector.

[Report a bug](https://github.com/run-as-root/magento2-prometheus-exporter/issues/new) · [Report a vulnerability privately](SECURITY.md) · [MIT license](LICENSE) · [run_as_root](https://www.run-as-root.sh)
