# Metric reference

The [collector pool](../../src/etc/di.xml) registers 30 metrics. The tables list the labels added by the exporter. Prometheus adds target labels such as `job` and `instance` when it scrapes [the endpoint](../../README.md#prometheus-setup).

Most of these metrics are **gauges**, even when their names end in `_total`. They represent the current state and can decrease. The two **counters** are marked below.

## Cron, indexers and cache

| Metric | Labels | Value |
| --- | --- | --- |
| `magento_cronjob_count_total` | `job_code`, `status` | Schedule rows grouped by job and status. |
| `magento_cronjob_broken_count_total` | — | Pending jobs that have an execution time but no finish time. |
| `magento_indexer_backlog_count_total` | `title` | Entries waiting for a scheduled indexer to process them. |
| `magento_indexer_changelog_count_total` | `title`, `status`, `isValid` | Rows in a scheduled indexer's changelog table. |
| `magento_indexer_last_call_seconds_count` | `title`, `status`, `isValid` | Seconds since the materialized view state was updated, measured at collection time. |
| `magento_cache_flush_count_total` | — | **Counter** of calls to the cache manager's flush method. |

A job can leave `cron_schedule` while its last count remains visible. Check the schedule before acting on a persistent running or error count. [PR #72](https://github.com/run-as-root/magento2-prometheus-exporter/pull/72) tracks this behavior.

## Orders and checkout

The four order and item gauges have a [five-minute collection interval](../../README.md#collection-and-cli). Orders use Magento's `state` label. Items use the individual item's `status`. The amount metrics have no currency label, so keep stores with different currencies separate.

| Metric | Labels | Value |
| --- | --- | --- |
| `magento_orders_count_total` | `state`, `store_code` | Orders by state. |
| `magento_orders_amount_total` | `state`, `store_code` | Sum of order grand totals. |
| `magento_orders_items_count_total` | `status`, `store_code` | Order item rows by item status. |
| `magento_orders_items_amount_total` | `status`, `store_code` | Sum of item row totals including tax. |
| `magento_quotes_over_item_limit_count_total` | `store_code` | Active carts with more than 100 items. |
| `magento_shipments_count_total` | `source`, `store_code` | **Counter** of shipments by inventory source. Requires the inventory shipment source table. |
| `magento_active_payment_methods_count_total` | `store_id`, `store_code` | Active payment methods. |
| `magento_active_shipping_methods_count_total` | — | Active shipping methods. |

## Catalog and attributes

| Metric | Labels | Value |
| --- | --- | --- |
| `magento_products_count_total` | — | Products in the catalog. |
| `magento_products_by_type_count_total` | `product_type` | Products by type, such as simple or configurable. |
| `magento_catalog_category_count_total` | `store_code`, `status`, `menu_status` | Categories grouped by active state and menu visibility. |
| `magento_complex_product_variations_above_recommended_level` | — | Configurable products with more than 50 variations. |
| `magento_products_with_bad_reviews_count_total` | `store_code` | Products with a rating summary below 60 out of 100. Requires `Magento_Review`. |
| `magento_eav_attribute_count_total` | — | Attributes across EAV entity types. |
| `magento_eav_attribute_options_above_recommended_level_total` | — | Attributes with more than 100 options. |

## Customers, content and installation

| Metric | Labels | Value |
| --- | --- | --- |
| `magento_customer_count_total` | `store_code` | Customer accounts by store. |
| `magento_customer_addresses_count_total` | — | Saved customer addresses. |
| `magento_customer_group_count_total` | — | Customer groups. |
| `magento_cms_block_count_total` | — | CMS blocks. |
| `magento_cms_page_count_total` | — | CMS pages. |
| `magento_store_count_total` | `status` | Store views grouped by enabled or disabled status. |
| `magento_website_count_total` | — | Websites. |
| `magento_admin_user_count` | — | Active admin users. |
| `magento_module_installed_count_total` | `magento_modules` | Modules in the module list. The label counts those whose names start with `Magento_`. |

See the [aggregator implementations](../../src/Aggregator) for the queries and the [CLI commands](../../README.md#collection-and-cli) to inspect the values saved on your installation.
