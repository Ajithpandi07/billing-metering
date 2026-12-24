# Subscription Billing & Usage Metering

Senior Laravel Developer take-home assignment.

## Status

| Assignment requirement | Status |
|---|---|
| 1. Normalized, indexed schema with 50L+ (5M+) row notes | Done, see [schema design](docs/schema-design.md). Measured with [5 million events](docs/benchmark.md) |
| 2. Idempotent `POST /usage` | Done |
| 3. Queued daily aggregation and cycle invoices with proration and overage | Done |
| 4. Cached plan/pricing lookups with invalidation | Done |
| 5. `GET /merchants/{id}/dashboard` | Done, with a portal page |
| 6. Usage rate limiting | Done |
| 7. Aggregation and billing tests | Done for the implemented features |
| Mid-cycle plan changes | Done, with customer requests, merchant approval, waivers and credit notes |

### Choices that go beyond the brief

- **Usage stops at 110% of the allowance.** The brief asks for overage billing and does not mention a limit. Units from 100% to 110% are billed as overage; anything above is refused until the plan changes or the cycle renews. This protects customers from surprise bills. The cost is less overage revenue and refused requests for busy customers. Plans with no included units have no cap. The levels are fixed in `app/Billing/UsageLimit.php` and `app/Billing/Charges.php`; a per-merchant setting, including "no cap", would be the next step.
- **Plan changes can need approval.** A merchant can change a plan directly. A customer sends a request, which the merchant approves or rejects.
- **Waivers and credit notes** let a merchant correct a charge without editing an issued invoice.
- **The customer outlook** (likely bill, plan comparison, usage chart) was added last and does not affect how customers are billed.

To review only what the brief asks for, start with [Usage API](#usage-api), [How invoicing works](#how-invoicing-works), [Plan price cache](#plan-price-cache), [Merchant dashboard](#merchant-dashboard) and [Tests](#tests).

## Setup

The project uses PHP 8.2, Laravel 12.78.0, a dedicated MySQL 5.7 database (`billing_metering`), Redis with project-specific prefixes, and the database queue driver. Laravel 12 was selected after Composer blocked Laravel 11 because of security advisories. There are twelve billing migrations after the Laravel defaults.

Requirements: PHP 8.2 or later with the `pdo_mysql` and `redis` extensions, Composer, MySQL 5.7 or later, and Redis. There is no frontend build step.

For a fresh local checkout, create a dedicated MySQL database named `billing_metering`, configure the database and Redis settings in `.env`, and run the following from the project directory:

```sh
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
```

`--seed` loads demo data and accounts, and only works in the local and testing environments. Then run each process in its own terminal:

```sh
php artisan serve --host=127.0.0.1 --port=8090
php artisan queue:work --queue=usage-aggregation --sleep=1 --timeout=30
php artisan queue:work --queue=billing --sleep=1 --timeout=75
php artisan schedule:work
```

| Process | Needed for |
|---|---|
| Web server | API and browser portal |
| `usage-aggregation` worker | Daily totals shown shortly after usage arrives |
| `billing` worker | Issuing invoices |
| Scheduler | Every minute: renew subscriptions and queue due invoices. Daily at 02:00 UTC: repair daily totals |

A plain `queue:work` listens only to the `default` queue and processes neither. Without the billing worker and the scheduler, no invoices are issued automatically. Once running, they create real cycles and invoices in the configured database.

## Initial business assumptions

- Single database, with merchant ownership recorded on tenant-scoped records.
- Monetary amounts stored as integer paise.
- Usage idempotency via an `Idempotency-Key` header and a unique database index.
- A plan change closes the previous subscription row and opens a new one. Immutable plan versions preserve the assigned price. Same-cadence changes retain the current cycle; monthly-to-annual or annual-to-monthly changes close the old cycle and start a new one.
- UTC calendar monthly and annual cycles, with fractional-day proration of base fees and included allowances. Calculate overage separately per plan segment, with no transfer of unused allowance.
- Usage is capped at 110% of the segment's included units, with warnings at 80%, 100% and 110%. A plan with no included units is metered with no cap.
- INR is the only currency. There is no payment collection or refund; a credit note reduces the amount due.
- A cycle that ends on schedule accepts late usage for one more hour, then closes and is invoiced. Exact accepted retries remain successful after closing.
- Project dashboard overage using observed complete days and compare equal elapsed days for month-over-month churn.

See [approved schema design](docs/schema-design.md) for relationships, constraints, indexing and the 5M-to-50M event growth strategy. See [benchmark](docs/benchmark.md) for measured results at 5 million events.

## AI prompt log

The files in [`prompts/`](prompts) hold the prompts verbatim, numbered in chronological order from `00-setup.md` to `07-cache-dashboard.md` (see [`prompts/README.md`](prompts/README.md) for a stage-by-stage index). Codex and Claude Code were used in parallel, and Antigravity for a late review of the prompt log; tool labels appear inline where recorded across files 00 to 07. Entry #20 in `00-setup.md` redacts 4 references to an unrelated existing local workspace, with a note at the top of that file.

### How AI was used

AI tools (Codex and Claude Code) wrote most of the code, tests and documentation, working in stages. Claude Code also helped word some prompts, including the usage API one; those requests are in the log.

| Decision made by the developer | Where |
|---|---|
| Laravel 12, after Laravel 11 was blocked by security advisories | `prompts/00-setup.md` |
| Schema and five billing policies approved before any migration was written | `prompts/02-schema-migrations.md` |
| Real HTTP tests for duplicates, tenant isolation and the rate limit | `prompts/04-usage-api.md` |
| Merchant approval, waivers and the 80%, 100% and 110% levels, set in a question-by-question interview before coding | `prompts/06-plan-changes-invoicing.md` |
| One hour for late usage, and a load benchmark before building further | `prompts/07-cache-dashboard.md` |

## Local demonstration data

Run `php artisan db:seed` after migrating. The demo seeder is restricted to the local and testing environments. Running again preserves existing demo rows and does not duplicate data. The seed dates are anchored to the initial demo merchant creation dates; use a fresh disposable database for a new relative-date fixture.

Two merchants (Alpha API Services and Beta Cloud Tools) each have seven customer profiles, three plans, an older Basic price version, and a newer Basic price version. Existing Basic subscribers retain the older price. Each merchant has a steady customer, a heavy user, a churn-risk customer, a dormant customer, a mid-cycle start, a mid-cycle upgrade, and an annual subscriber. Previous-month invoices are historical fixtures with exact integer proration; later cycles are invoiced by the real billing job. Usage is simulated through the last complete UTC day of the seed anchor, and daily totals match the source events.

Demo-only merchant API keys: `billing-demo-alpha-local-only-2026` and `billing-demo-beta-local-only-2026`. The database stores SHA-256 hashes. These deterministic keys are for this isolated fixture and must never be used for real merchants.

| Scenario | Alpha customer | Beta customer |
|---|---|---|
| steady | Lakeview Dental Care | Marigold Florists |
| heavy | Kaveri Logistics | Vertex Couriers |
| churn-risk | Sunrise Bakery | Copperpot Kitchens |
| dormant | Oakridge Interiors | Hilltop Furniture |
| mid-cycle | Pixel Print Studio | Juniper Wellness |
| upgrade | Meridian Travels | Anchor Textiles |
| annual | Bluestone Academy | Cedar Grove School |

The scenario is stored as the customer's external reference and used in the demo sign-ins below.

| Demo access | Value |
|---|---|
| Portal at <http://localhost:8090/login> | `merchant@alpha.test` or `steady@alpha.test`, password `BillingDemo!2026` |
| Customer API token | `Authorization: Bearer customer-demo-alpha-steady-local-only-2026` |
| Other customers | Replace `steady` with `dormant`, `heavy`, `upgrade`, `annual`, `mid-cycle` or `churn-risk`. Replace `alpha` with `beta` for the second merchant |

## Models and tenant access

The ten core business tables have Eloquent models and factories. Stage 4B adds plan changes, usage meters, usage warnings, invoice adjustments and command receipts. Tenant-owned models expose `forMerchant($merchantId)` and relationships. For request-facing operations, resolve the authenticated merchant and explicitly scope each independent query. Cross-tenant or cross-customer composite foreign keys provide a second layer of protection for writes. Cross-tenant jobs must deliberately dispatch work per merchant. No global scope relies on an HTTP session.

Historical price versions, individual events, issued invoices and invoice items reject Eloquent instance updates and deletes. Subscription periods reject reassignment of their original plan, customer or start date, and a closed period cannot be reopened through model operations. Query Builder bulk writes bypass model events; service code must preserve these invariants and use the approved locking strategy.

When creating related fixtures, use parent relationships (`for($customer)` or `for($plan)`) or explicitly provide matching merchant/customer IDs. `SubscriptionFactory::forCycle()` creates a compatible subscription. Reuse its ID explicitly when generating multiple events for the same cycle and subscription.

### Stage 2 verification

- Fresh migration and seed succeeded against a temporary isolated MySQL database, which was removed after verification.
- Repeated seeding in the project's main database preserved counts: 2 merchants, 14 customers, 6 plans, 8 plan versions, 16 subscriptions, 26 cycles, 1,172 usage events, 586 daily aggregates, 12 invoices and 14 invoice items.
- All ten factories created valid records in a rolled-back transaction; tenant scopes, history protections, foreign key rejection of a cross-tenant cycle, daily aggregate reconciliation and invoice item totals were checked.

### Browser review of sample data

Start the local server with `php artisan serve --host=127.0.0.1 --port=8090`, then open <http://localhost:8090/demo-data>. The merchant selector displays the scoped plan versions, subscription history, billing cycles, historical invoice fixtures, daily usage and raw events. This read-only page is available only to loopback requests in the local environment. It is separate from the merchant dashboard described below.

## Usage API

`POST /usage` accepts JSON with `customer_id` (positive integer), `units` (1–1,000,000,000), and `occurred_at` (RFC 3339 timestamp with explicit timezone, up to six fractional digits). The API requires an `X-API-Key` header and an `Idempotency-Key` header (1–100 characters, letters/digits/`.`/`_`/`:`/`-`). Merchant identity comes from the API key, not the body. Unexpected body fields are rejected. The key is merchant-scoped and case-sensitive.

Example against the local demo server, using Alpha's seeded steady customer (ID 1). Keep the timestamp and key identical when retrying.

```sh
usage_timestamp=$(date -u +%Y-%m-%dT%H:%M:%SZ)
curl -i -X POST http://localhost:8090/usage \
  -H 'Content-Type: application/json' \
  -H 'X-API-Key: billing-demo-alpha-local-only-2026' \
  -H 'Idempotency-Key: manual-example-001' \
  -d "{\"customer_id\":1,\"units\":17,\"occurred_at\":\"$usage_timestamp\"}"
```

| HTTP status | Meaning |
|---|---|
| 201 | Usage accepted; an exact retry returns the same event and response |
| 401 | Missing, invalid or inactive merchant key |
| 404 | Customer missing, inactive or owned by another merchant |
| 409 | Key reused with a different payload, no entitlement, cycle unavailable/closed, or usage limit exceeded (`X-Usage-Remaining` header) |
| 422 | Invalid body, timestamp or idempotency header |
| 429 | More than 120 requests in the key's 60-second window (`Retry-After` header) |
| 503 | Redis rate limiter unavailable |

The unique database key is the final arbiter of concurrent idempotency. Shared customer and cycle row locks coordinate ingestion with plan changes and billing closure; initializing a missing current cycle uses an exclusive customer lock. Duplicate-key conflicts are resolved by reading the committed original event after rollback. Redis atomically admits each authenticated request into its key-specific rate window, including retries and invalid authenticated requests. Each accepted event also updates a locked usage counter for the customer's current plan segment, which enforces the 110% cap under simultaneous requests. A batch that would exceed the cap is refused as a whole. The cap only prevents consumption if the caller waits for the 201 before providing the service.

### Real HTTP verification

The reproducible verification script is [tests/Manual/verify_usage_http.py](tests/Manual/verify_usage_http.py). It expects a freshly seeded disposable MySQL database and a fresh, isolated Redis prefix, and inserts test records. From the project directory:

```sh
mysql -uroot -e 'CREATE DATABASE billing_metering_usage_verify CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
DB_DATABASE=billing_metering_usage_verify REDIS_PREFIX=billing_usage_verify_run1_ php artisan migrate --seed
DB_DATABASE=billing_metering_usage_verify REDIS_PREFIX=billing_usage_verify_run1_ APP_DEBUG=false PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8091 -t public public/index.php
```

In another terminal:

```sh
python3 tests/Manual/verify_usage_http.py --database billing_metering_usage_verify
```

Stop the disposable server after the verification and remove the disposable database. Use a new Redis prefix for each run; limiter keys expire automatically. The main demo database is independent. See [usage API verification results](docs/usage-api-verification.md).

## Near real time daily usage

Each newly accepted usage event queues a refresh for its UTC date after commit, including earlier dates in open cycles. Exact retries do not queue another refresh. Waiting jobs for the same merchant, customer, cycle and day coalesce through the application cache, which is Redis in the local setup. The worker sums only that customer/day's raw events and replaces each subscription segment's totals. The demo page polls the displayed daily totals every five seconds and shows when each row was recomputed.

Visibility depends on queue lag and the browser refresh interval. The row timestamp records when the aggregation query began, not a guarantee that every accepted event is already visible. For manual repair, run `php artisan usage:reconcile --date=YYYY-MM-DD` (omit the date to reconcile all open dates). Configure `schedule:run` or run `schedule:work` to enable the daily 02:00 UTC repair. It covers failed or missed dispatch and recomputes only days with usage. Once a cycle begins closing, the invoice job owns its reconciliation.

## Plan changes, invoices and credits

Merchants authenticate with `X-API-Key`, customers with a bearer token. Every `POST` needs a JSON object body and an `Idempotency-Key` header; retrying with the same key and body returns the original result. Requests are limited to 120 per minute per credential. The portal offers the same actions.

| Method and path | Who | Purpose |
|---|---|---|
| `GET /plans` | Both | Currently offered price versions |
| `GET /me/usage` | Customer | Usage, limit, warnings and invoice estimate |
| `GET /customers`, `GET /customers/{id}/usage` | Merchant | The same for the merchant's customers |
| `POST /me/plan-change-requests` | Customer | Request a change: `plan_version_id` |
| `GET /me/plan-change-requests` | Customer | Request history and decisions |
| `GET /plan-change-requests` | Merchant | All requests |
| `POST /plan-change-requests/{id}/approve` | Merchant | Optional waivers, see below |
| `POST /plan-change-requests/{id}/reject` | Merchant | `reason` required |
| `POST /customers/{id}/plan-changes` | Merchant | Change a plan directly: `plan_version_id`, optional waivers |
| `GET /invoices`, `GET /invoices/{id}` | Both | Issued invoices and their line items |
| `POST /invoices/{id}/credits` | Merchant | Credit a charge: `subscription_id`, `kind` (`upgrade` or `overage`), `reason` |

- Add `?plan_version_id=3` to either usage endpoint to preview the cost of a change.
- The waivers are `waive_upgrade` (the higher base fee for the rest of the cycle), `waive_overage` (the old plan's overage) and `waive_new_overage` (the new plan's overage). Each needs a `reason`.
- Send `expected_subscription_id` with an approval or direct change to have it refused if the plan changed after the quote was shown.

### Worked example: switch plan, get invoiced, issue a credit

Alpha's steady customer moves from monthly to annual. The change closes the monthly cycle, so the billing worker issues its invoice within seconds. This changes the demo data.

```sh
B=http://localhost:8090
curl -X POST $B/me/plan-change-requests -H 'Content-Type: application/json' \
  -H 'Authorization: Bearer customer-demo-alpha-steady-local-only-2026' \
  -H 'Idempotency-Key: example-request' -d '{"plan_version_id":4}'

# Use the id returned above
curl -X POST $B/plan-change-requests/1/approve -H 'Content-Type: application/json' \
  -H 'X-API-Key: billing-demo-alpha-local-only-2026' \
  -H 'Idempotency-Key: example-approve' -d '{}'

curl $B/invoices -H 'X-API-Key: billing-demo-alpha-local-only-2026'

# Use the invoice id and the subscription_id of the line to credit
curl -X POST $B/invoices/13/credits -H 'Content-Type: application/json' \
  -H 'X-API-Key: billing-demo-alpha-local-only-2026' -H 'Idempotency-Key: example-credit' \
  -d '{"subscription_id":1,"kind":"overage","reason":"Goodwill"}'
```

A real run on a scratch database, after raising usage to the 11,000 unit cap, gave this for Basic v1 (₹1,000, 10,000 units, ₹0.10 per extra unit), active for 23 days 8 hours 5 minutes of December:

| Amount | Paise | Calculation |
|---|---|---|
| Base | 75,281 | 100,000 × active time ÷ 31 days, rounded half up |
| Overage | 34,720 | (11,000 used − 7,528 prorated allowance) × 10 |
| Invoice total | 110,001 | Never changes after issue |
| Credit note | −34,720 | Recorded separately |
| Amount due | 75,281 | |

The credit is refused with 409 if the line has no overage, as with this customer's seeded usage early in the cycle.

### How invoicing works

1. `billing:dispatch` runs every minute. It first queues one `IssueInvoice` job per cycle that ended at least an hour ago (`BILLING_LATE_USAGE_GRACE_MINUTES`). A monthly/annual switch closes its cycle at once and is invoiced without the wait. It then opens each customer's next cycle, 100 customers per transaction, including customers with no usage and any periods missed during an outage.
2. The job marks the cycle `closing`, which blocks new usage, and rebuilds the daily totals from raw events.
3. It then writes the invoice, line items and waivers in a single transaction. A failed attempt leaves the cycle `closing`, and the scheduler queues it again. A unique index allows only one invoice per cycle.

One customer with inconsistent data does not stop the others: the error is logged, the remaining customers are processed, and the command exits with a failure status.

### Known limitations

- **Usage more than an hour late is refused** once its cycle has closed, and so is late usage for a cycle closed by a monthly/annual switch.
- **Changing plan shrinks the old allowance.** The old plan's allowance is prorated to the time it was active, so usage that was within the allowance can become overage, as in the example above. The quote shows this before approval.
- **Very small allowances late in a cycle.** Starting or changing plan shortly before the cycle ends gives a small prorated allowance and an equally small cap, possibly zero, until renewal.
- **Credits cover a whole charge.** Partial credits are not supported. Seeded historical invoices have no recorded upgrade difference, so only their overage can be credited.
- **Outdated requests.** If a plan gets a new price while a request is pending, the request can only be rejected and submitted again.
- **Per-customer locking.** Enforcing the cap serializes simultaneous usage writes for one customer. Other customers are unaffected. With 8 writers on one customer, the benchmark still recorded 344 events per second.
- **Not included.** There are no endpoints to create plans or start or cancel subscriptions. Prices change through a command. Warnings are shown in the portal and API, not emailed.

## Plan price cache

Each merchant's plans and price versions are cached in Redis as one list. Usage recording, estimates, invoices, `GET /plans` and the dashboard read prices from it.

- **Invalidation:** saving a plan or adding a price version replaces the merchant's cache generation after the database commit. The generation is part of the key, so an old list written late by another request is never read.
- **Expiry:** 10 minutes (`BILLING_PRICE_CACHE_SECONDS`), as a backstop. Bulk SQL edits bypass model events and rely on it.
- **Future prices:** effective dates are checked on every read, so a scheduled price starts on time without invalidation.
- **Correctness:** existing subscribers keep their price version, which never changes. Requesting, approving or applying a plan change reads offered prices from the database, not the cache.

To see it work, note `GET /plans`, add a price version, and call it again:

```sh
php artisan plans:price 2 --base=210000
```

Do not use `artisan cache:clear` on a shared Redis server. It empties the whole Redis database, including other applications' keys.

## Customer outlook

The customer page, and `outlook` in `GET /me/usage` and `GET /customers/{id}/usage`, answer the questions a customer usually has to ask support. Nothing here changes billing.

| Shown | How it is worked out |
|---|---|
| Likely bill | Average over complete days, extended to the end of the period. Same projection as the merchant dashboard, including the 110% cap and waivers |
| Run-out dates | When that average passes the allowance, and when it reaches the cap |
| Which plan suits this usage | Average month (365 days / 12) on the current plan and each offered plan. Annual plans use a year's units and a twelfth of the cost. Plans whose cap is too low are never suggested |
| Daily usage | The customer's last 30 days |
| Print or save as PDF | On each invoice, using the browser's print dialog |

`outlook` is `null` until one full day on the current plan has been measured. For a blocked customer the average understates real demand, and the page says so.

## Merchant dashboard

`GET /merchants/{id}/dashboard` with the merchant's `X-API-Key`, or <http://localhost:8090/portal/dashboard> when signed in as a merchant. Another merchant's ID returns 404, and customers get 403.

```sh
curl http://localhost:8090/merchants/1/dashboard -H 'X-API-Key: billing-demo-alpha-local-only-2026'
```

| Metric | Definition |
|---|---|
| Top 5 customers | Units this UTC calendar month, including today. Also shows the share of the current cycle's allowance used and a `usage_status`: `heavy` (over the allowance), otherwise `growing` (up 20% or more on the same days last month), `dropping` (down more than 50%), `new` or `steady` |
| Projected overage | Each customer's average over complete days, extended to the end of the cycle and priced per plan segment. It stops at the 110% cap, because usage beyond that is refused, and excludes waived overage. No projection is made before the first complete day |
| Churn risk | Usage down by more than 50%, comparing the same number of complete days in this month and the previous one. Exactly 50% does not count. Empty on the 1st |
| Overage customers | The five largest contributors to the projected overage |
| Current cycle, active plans, daily usage | Totals for the wireframe's other panels |

All figures come from the daily totals, never raw events, and the number of queries does not grow with customers up to 500; larger merchants are read in pages of 500. The result is cached per merchant for 60 seconds (`BILLING_DASHBOARD_CACHE_SECONDS`): `as_of` shows when it was calculated and `usage_updated_at` how fresh the totals are. Inactive customers are excluded.

## Tests

The billing and dashboard tests need a seeded, disposable MySQL database whose name starts with `billing_metering_test`. They are **skipped** on any other database, including the demo one, and each test rolls back its changes.

```sh
mysql -uroot -e 'CREATE DATABASE billing_metering_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
export APP_ENV=testing DB_DATABASE=billing_metering_test
export REDIS_PREFIX=billing_test_ CACHE_PREFIX=billing_test_
php artisan migrate --seed
php vendor/bin/phpunit
```

Latest result, 24 December 2026: 26 tests, 178 assertions, all passing. See [Stage 4B](docs/stage-4b-verification.md) and [Stage 5](docs/stage-5-verification.md) verification for the scenarios and the checks run with real HTTP requests and workers.
