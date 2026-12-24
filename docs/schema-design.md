# Database schema — approved

## Environment and scope

The assignment requires merchant plans, subscriptions, high-volume daily usage, idempotent ingestion, queued aggregation, cycle invoices, plan changes and dashboard metrics. The local standalone project runs Laravel 12.78.0, PHP 8.2.32 and MySQL 5.7.29 with strict mode, Redis and the database queue. The default Laravel infrastructure tables, the ten core billing tables below and the Stage 4B workflow tables are present in the dedicated local database.

Use InnoDB, UTC timestamps, unsigned BIGINT primary keys and integer paise for money. Treat INR as the exercise currency. All tenant-owned business tables include `merchant_id`; Laravel infrastructure tables are global. Pricing versions and issued invoices are immutable. Repeating tenant/customer identifiers in fact tables is deliberate, to support isolation, composite foreign keys and reporting without large joins.

## ER diagram

```mermaid
erDiagram
    MERCHANTS ||--o{ CUSTOMERS : owns
    MERCHANTS ||--o{ PLANS : defines
    PLANS ||--o{ PLAN_VERSIONS : prices
    CUSTOMERS ||--o{ SUBSCRIPTIONS : subscribes
    PLAN_VERSIONS ||--o{ SUBSCRIPTIONS : fixes_price
    CUSTOMERS ||--o{ BILLING_CYCLES : billed_in
    SUBSCRIPTIONS ||--o{ USAGE_EVENTS : receives
    BILLING_CYCLES ||--o{ USAGE_EVENTS : contains
    SUBSCRIPTIONS ||--o{ DAILY_USAGE_AGGREGATES : summarizes
    BILLING_CYCLES ||--o{ DAILY_USAGE_AGGREGATES : contains
    BILLING_CYCLES ||--o| INVOICES : produces
    INVOICES ||--o{ INVOICE_ITEMS : contains
    SUBSCRIPTIONS ||--o{ INVOICE_ITEMS : charges
```

## Recommended tables

Every table also has a creation timestamp; mutable entities have update timestamps. All timestamps that determine billing boundaries use UTC `DATETIME(6)`. Dates use `DATE`. Monetary fields and usage totals are unsigned BIGINT. Statuses use application-validated strings. MySQL 5.7 does not enforce CHECK constraints, so domain validation and transactional locks enforce business invariants.

| Table | Main columns and meaning |
|---|---|
| `merchants` | `id`, `name` VARCHAR(150), `api_key_hash` CHAR(64) ASCII binary, `active` BOOLEAN. Store only the hash of a high-entropy merchant key. |
| `customers` | `id`, `merchant_id`, `external_reference` VARCHAR(100), `name` VARCHAR(150), `active` BOOLEAN. External reference is unique within a merchant. |
| `plans` | `id`, `merchant_id`, `name` VARCHAR(150), `active` BOOLEAN. Stable product identity. |
| `plan_versions` | `id`, `merchant_id`, `plan_id`, `version` INT, `base_price_paise`, `included_units`, `overage_rate_paise`, `billing_interval` VARCHAR(16) (`monthly`, `annual`), `effective_from`. Pricing changes create immutable rows. |
| `subscriptions` | `id`, `merchant_id`, `customer_id`, `plan_version_id`, `starts_at`, nullable `ends_at`. Every row is a period of entitlement at one price. A plan change ends the old row at the effective timestamp and inserts the next. A row may span multiple billing cycles. |
| `billing_cycles` | `id`, `merchant_id`, `customer_id`, `starts_at`, `ends_at`, `nominal_starts_at`, `nominal_ends_at`, `billing_interval`, `status` (`open`, `closing`, `invoiced`), nullable `closed_at`. Actual service bounds may be shorter than the nominal calendar period. |
| `usage_events` | `id`, `merchant_id`, `customer_id`, `subscription_id`, `billing_cycle_id`, `idempotency_key` VARCHAR(100) ASCII binary, `payload_hash` CHAR(64) ASCII binary, `occurred_at`, `usage_date`, `units`. Append-only. `usage_date` is the UTC date derived from the timestamp. |
| `daily_usage_aggregates` | `id`, `merchant_id`, `customer_id`, `billing_cycle_id`, `subscription_id`, `usage_date`, `total_units`, `event_count`, `aggregated_at`. A daily bucket per subscription period and cycle. |
| `invoices` | `id`, `merchant_id`, `customer_id`, `billing_cycle_id`, `base_total_paise`, `overage_total_paise`, `total_paise`, `issued_at`. Exactly one invoice per closed cycle. |
| `invoice_items` | `id`, `merchant_id`, `customer_id`, `invoice_id`, `subscription_id`, `period_starts_at`, `period_ends_at`, `base_price_paise`, `included_units`, `overage_rate_paise`, `prorated_base_paise`, `prorated_included_units`, `actual_units`, `overage_units`, `overage_amount_paise`, `line_total_paise`. One immutable item per subscription period overlapping the invoice cycle. Snapshot values are intentional financial audit records. |

The merchant key is sufficient for the exercise; a separate API-key table can be added if multiple keys per merchant or independent rotation is needed. Merchant identity is derived from the authenticated key, never trusted from a request body.

## Keys and indexes

All `id` columns are primary keys. Every tenant-owned table references its merchant. Parent rows also carry explicitly unique composite keys where required by child references; for example, customers, plans and plan versions have `UNIQUE (merchant_id, id)`. Subscriptions, billing cycles and invoices have `UNIQUE (merchant_id, customer_id, id)`. These are redundant with globally unique IDs but allow composite FK checks that prevent a wrong-tenant or wrong-customer reference. InnoDB may create supporting foreign-key indexes automatically; migrations should declare them intentionally and avoid duplicate index prefixes.

| Table | Additional unique constraints and query indexes |
|---|---|
| merchants | UNIQUE `(api_key_hash)` |
| customers | UNIQUE `(merchant_id, external_reference)`, UNIQUE `(merchant_id, id)` |
| plans | UNIQUE `(merchant_id, id)` |
| plan_versions | UNIQUE `(merchant_id, plan_id, version)`, UNIQUE `(merchant_id, id)`, INDEX `(merchant_id, plan_id, effective_from, id)` for effective price lookup |
| subscriptions | UNIQUE `(merchant_id, customer_id, id)`, UNIQUE `(merchant_id, customer_id, starts_at)`, INDEX `(merchant_id, customer_id, starts_at, ends_at)`, INDEX `(merchant_id, plan_version_id)` |
| billing_cycles | UNIQUE `(merchant_id, customer_id, id)`, UNIQUE `(merchant_id, customer_id, starts_at)`, INDEX `(status, ends_at, id)` for closing due cycles |
| usage_events | UNIQUE `(merchant_id, idempotency_key)`, INDEX `(merchant_id, customer_id, billing_cycle_id, usage_date, subscription_id, units)` for daily totals, cycle reconciliation and the cycle FK, INDEX `(merchant_id, customer_id, subscription_id)` for the subscription FK |
| daily_usage_aggregates | UNIQUE `(merchant_id, customer_id, billing_cycle_id, subscription_id, usage_date)`, INDEX `(merchant_id, usage_date, customer_id, total_units, aggregated_at)` for the dashboard, INDEX `(merchant_id, customer_id, subscription_id)` for the subscription FK |
| invoices | UNIQUE `(merchant_id, customer_id, id)`, UNIQUE `(merchant_id, customer_id, billing_cycle_id)`, INDEX `(merchant_id, issued_at, id)` |
| invoice_items | UNIQUE `(merchant_id, customer_id, invoice_id, subscription_id)`, INDEX `(merchant_id, customer_id, subscription_id)` |

Migration `2026_12_24_000012` changed the usage and dashboard indexes after measuring; see [benchmark](benchmark.md). Totals are now read from the index alone, and each usage write maintains one index fewer.

Composite references are: plan_versions → plans; subscriptions → customers and plan_versions; billing_cycles → customers; usage_events and daily_usage_aggregates → subscriptions and billing_cycles; invoices → billing_cycles; invoice_items → invoices and subscriptions. Use the corresponding merchant and customer columns in every reference where applicable. Restrict deletion of financial or usage history. Tenant filters remain required in all Eloquent and query-builder access paths.

## Ingestion and aggregation

1. Resolve merchant from API key, validate a positive integer unit count and timestamp (reject future timestamps), check for an existing idempotency key before checking cycle status, and resolve the subscription and billing cycle active at that timestamp. Intervals are half-open `[start, end)`.
2. Insert an event under the unique merchant/idempotency key using a transaction. On duplicate, load the existing record and compare the canonical payload hash (customer, timestamp and units). A matching retry succeeds with the original result; a changed payload returns HTTP 409. Keep the key and hash for as long as retries must be deduplicated. Never perform a separate read-then-insert without handling duplicate-key races.
3. A shared lock on the cycle row during the insert permits concurrent writes while coordinating with the exclusive lock that transitions the cycle to `closing`. Acquire a shared customer lock before resolving entitlement and then acquire the shared cycle lock. Plan changes and cycle creation acquire the exclusive customer lock first, preventing overlapping subscriptions/cycles. If a renewal cycle does not exist, retry creation under the exclusive customer lock and use the same uniqueness constraints. Always lock customer before cycle, including during cycle close; retry transient deadlocks. MySQL cannot enforce non-overlap using a unique index alone.
4. Aggregate by merchant/customer/day and subscription/cycle in bounded jobs. Use indexed keyset chunks (for example 1,000 customers per dispatcher page, bounded date ranges per worker); replace each bucket with the SUM and COUNT of its source rows. Prevent overlapping workers for the same bucket using a shared Redis lock or transactional coordination. Replacement is retry-safe. Revisit current dates frequently and sweep all open dates in bounded pages so older late arrivals are included. The final invoice reconciliation is authoritative even if a dashboard sweep is still pending. Avoid relying on a monotonically increasing event ID as a committed-event watermark, because auto-increment allocation and commit order can differ.
5. At cycle end, atomically move the cycle to `closing`, blocking new events for that cycle. Reconcile all its buckets from raw events in bounded chunks, then calculate and persist the invoice, items and `invoiced` status within a transaction. A unique invoice key and a lock on the cycle protect against concurrent or retried invoice jobs. A failed job can resume a `closing` cycle and repeat reconciliation. Serialize ordinary aggregate writes against final reconciliation for that cycle. An exact replay of a previously accepted request can still return success after closing; new late events are rejected under the proposed policy.

## Billing policy (approved)

Calendar monthly and annual cycles in UTC. For mid-cycle starts, nominal boundaries stay fixed and the actual cycle starts on the subscription start. Same-cadence plan changes retain the cycle and produce separate invoice items; different-cadence changes close the current cycle at the change timestamp and start a new cycle bounded by the new calendar period. The new plan price applies immediately. Existing subscriptions retain their assigned immutable price version until an explicit plan change.

Apply daily proration to both base price and included units, including fractional UTC days for a change during the day. For each subscription/cycle intersection, `fraction = active duration / nominal cycle duration`. Round prorated base price to the nearest paise (half up), included units down to whole units; calculate overage as `max(0, actual units - prorated included units) × rate`. Persist each segment, sum segment totals into a single invoice. No unused allowance is transferred across segments. Use integer arithmetic or exact decimal/rational math with overflow limits, avoiding floating point money calculations.

Example: 30-day month, ₹1,000 base, 10,000 included units, ₹0.10 per additional unit. Active for 15 days with 7,000 units: base ₹500, included 5,000, overage 2,000 × ₹0.10 = ₹200, invoice ₹700. For a same-cadence change, calculate each segment using its own price and usage, but the same cycle denominator.

## Dashboard and scalability

- Top five: sum daily aggregate units by customer for the current UTC calendar month, sort descending; use a deterministic customer ID tie-breaker.
- Projected overage: estimate usage for the remaining active plan segment from completed-day observed usage, using actual usage for completed segments. Apply the prorated allowances and rates to each segment, then sum per merchant. Use zero projection with no elapsed observation. Since Stage 4B refuses usage above 110%, the projection stops at that cap and excludes waived overage. Show an as-of timestamp.
- Churn risk: compare current month-to-date through the last complete UTC day with the same number of days in the previous month (cap both at the shorter period). Show customers with previous usage above zero and current usage strictly below half; include zero-current-use customers using a left join/conditional aggregation.
- The schema was measured with five million events; see [benchmark](benchmark.md). Append-only rows with compact keys, bounded payloads, selective composite indexes and keyset scans keep ingestion and daily aggregation proportional to relevant data. Daily totals are computed separately from raw writes. The usage cap added in Stage 4B does lock one `usage_meters` row per customer, cycle and plan segment, which serializes simultaneous writes for the same customer but not across customers; see the benchmark for the single-customer result. Dashboard queries use the smaller daily table; monthly totals could be precomputed if query profiling justifies it. Cache plan versions in Redis by merchant and version (immutable keys) and invalidate the current-plan/version lookup after a committed price update. Avoid caching uncommitted writes.
- A practical validation would seed realistic skewed data at 5M events, inspect EXPLAIN for ingestion lookups, per-customer daily scans and month dashboards, then measure ingest throughput, queue lag and latency. The first two parts were done at 5M; queue lag was not measured. Inspect index size and write amplification; remove demonstrably redundant indexes only after measuring.
- Consider archival of invoiced raw events with retained idempotency ledger if retention permits, separate reporting storage, or partitioning only after profiling. MySQL 5.7 native partitioning imposes restrictions on [unique keys](https://dev.mysql.com/doc/mysql-reslimits-excerpt/5.7/en/partitioning-limitations-partitioning-keys-unique-keys.html) and [foreign keys](https://dev.mysql.com/doc/mysql-partitioning-excerpt/5.7/en/partitioning-limitations.html); adding a date partition key to the existing unique idempotency index would weaken cross-date retry protection. A separate globally unique deduplication ledger and redesigned FK/partition layout would be required before such a migration. Keep the initial schema unpartitioned and preserve invoice evidence.

## Approved business decisions

1. UTC calendar monthly and annual cycles, daily proration of both base fees and included units (fractional days for immediate changes), and per-segment overage with no allowance transfer.
2. A change between monthly and annual plans closes the old cycle immediately, invoices it, and starts a new cycle. Same-cadence changes keep one invoice.
3. Accept late events only while their billing cycle is open, with new events rejected once closing begins. Exact accepted request retries remain successful. On 24 December 2026 the owner added a one-hour grace period before a scheduled cycle starts closing.
4. Use the dashboard estimates and comparable month-to-date churn definition above.

The owner approved all five recommendations in the Plannotator Inbox. See [the recorded answers](../prompts/02-schema-migrations.md).

## Implementation status

Ten Laravel migrations were successfully applied to `billing_metering` on MySQL 5.7.29. All ten tables use InnoDB. Migration status, actual unique indexes and composite foreign keys were inspected via MySQL metadata. The usage API, aggregation, plan changes and invoicing are implemented on this schema. The pricing cache and dashboard were added in Stage 5.

Design for growth toward 50 million historical events (10× the assignment target). Measure 5 million as the primary benchmark and attempt 50 million only if time and local resources allow. Stored event volume and request throughput are distinct measurements. The 5 million run is complete. The 50 million run was started but stopped before any measurement.

### Stage 2 models and fixtures

All ten business tables have corresponding Eloquent models and factories. The `TenantModel::forMerchant()` scope is explicit; relationship IDs are globally unique and composite foreign keys enforce their tenant/customer ownership. `ImmutableTenantModel` protects historical data through Eloquent model operations; query-builder updates and deletes must obey the same rules at the service layer. Subscription start and price assignment are protected from model changes, and closed rows cannot be reopened through model operations.

The local fixture seeder provides two merchants, calendar billing cycles, historic plan versions, proration and plan-change examples, raw usage and matching daily totals and historical invoices. Both fresh migration and seed on a disposable database, and repeat seeding on the project database, passed. The historical invoice fixtures are independently calculated seed data.

### Stage 4B workflow tables

Migration `2026_12_24_000011` is additive. Every new table carries `merchant_id` and `customer_id` with the same composite foreign keys.

| Table | Purpose and key constraint |
|---|---|
| `plan_changes` | Requests and decisions, with waiver choices, reason and actor. A nullable `pending_slot` in a unique index allows one pending request per customer |
| `usage_meters` | Accepted units per cycle and subscription segment, locked while enforcing the 110% cap. Unique per segment |
| `usage_warnings` | 80%, 100% and 110% crossings. Unique per segment and threshold |
| `invoice_adjustments` | Waivers applied at issue and later credit notes. Unique per invoice, segment and charge kind |
| `billing_commands` | Stored results for retried commands. Unique hash of owner, actor and idempotency key |

It also adds `users.merchant_id`, `users.customer_id` and a hashed `users.token_digest` for portal and customer API access, and `invoice_items.upgrade_eligible_paise`. Issued invoice amounts are never changed; `invoice_adjustments` with source `credit` reduce the amount due.
