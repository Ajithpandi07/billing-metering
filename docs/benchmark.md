# Load benchmark

Run on 24 December 2026 with 5 million usage events. A 50 million (10×) run was started and **stopped at about 29 million rows** because the computer ran low on memory. It produced no measurements, so everything about 50 million below is an expectation, not a result.

## Setup

- A shared 8-thread developer laptop with 15 GB of memory, NVMe disk and other applications running. Not a server, and not idle.
- A separate MySQL 5.7.29 instance with a 2 GB buffer pool and a disk flush on every commit (`innodb_flush_log_at_trx_commit=1`).
- 10,000 customers of 20 merchants over 53 days. One merchant has 2,000 customers and the busiest ones; the busiest customer has about 50,000 events.
- The tool calls the application's own usage, aggregation, invoice and dashboard code. HTTP, authentication and rate limiting are not included.

## Results at 5 million events

Fresh data and the final code:

| Operation | Result |
|---|---|
| Storage | 0.92 GB of rows and 0.80 GB of indexes |
| Record usage, 1 writer | 33 events per second, median 26 ms |
| Record usage, 8 writers | 147 events per second, median 36 ms, 95% within 163 ms |
| Record usage, 8 writers, all for one customer | 344 events per second, median 18 ms |
| Daily total for one customer | Median 50 ms with 4 workers; 55 ms for the busiest customer |
| Issue an invoice | 81 per second with 4 workers, median 29 ms; 54 ms for the largest one tested (4,616 events) |
| Dashboard, 2,000 customers | 1.15 s to calculate, then cached for 60 seconds |
| Dashboard, 421 customers | 0.28 s to calculate |
| Month-end renewal of 10,000 customers | 80 s |

No request or job returned an error. Retry lookups read one row through the unique index.

**These numbers vary between runs.** Two earlier runs the same day recorded 277 and 274 events per second with 8 writers, on the same hardware. The final run had more competing disk activity. Treat them as an order of magnitude.

## Problems found and fixed

| Problem | Before | After |
|---|---|---|
| Month-end renewal handled one customer per transaction, and queued invoices only when it had finished | 434 s | 71–80 s, with 100 customers per transaction and invoices queued first |
| The dashboard looked up the customer for every daily row, and repeated price calculations | 1.76 s | 1.15 s, plus the 60-second cache |
| Two usage indexes overlapped and did not contain the units being summed | 0.94 GB of indexes | 0.80 GB: one index replaces both and answers totals without reading rows |

The index change did not measurably speed up writes or aggregation at this size, where most data fits in memory. Its benefit should show when the data is larger than memory, but that has not been measured.

## What this means for growth

- **Main limit on writes:** each event commits twice, once for the event and once for its queued aggregation job, and each commit waits for the disk. A Redis queue would remove one of the two.
- **Rate limit:** 120 requests a minute per merchant key allows at most 172,800 events a day, because each request carries one event. A high-volume merchant would need a batch endpoint or a higher limit, well before the database becomes the bottleneck.
- **Dashboard:** its cost grows with a merchant's customers and days, not with raw events. Beyond several thousand customers per merchant, calculate it in a scheduled job instead of on request.
- **At 50 million events:** expect roughly 17 GB for usage rows and indexes, by simple multiplication. Lookups stay narrow because every query starts with merchant and customer. The unique idempotency index receives random keys, so it is the first thing likely to slow down once it no longer fits in memory.
- **Beyond that:** archive raw events of invoiced cycles, keeping their idempotency keys. See the partitioning notes in [schema design](schema-design.md).

## Repeat it

Use a MySQL instance you can throw away. The tool refuses any database not named `billing_metering_benchmark_*`.

```sh
export DB_DATABASE=billing_metering_benchmark_5m REDIS_PREFIX=billing_bench_ CACHE_PREFIX=billing_bench_
php artisan migrate
php tests/Benchmark/run.php seed --events=5000000 --customers=10000 --merchants=20
php tests/Benchmark/run.php measure
CACHE_STORE=array php tests/Benchmark/run.php renew
```

`measure` issues the invoices it times, so seed again before repeating it. For 50 million, use `--events=50000000 --customers=50000 --merchants=50` with at least 40 GB of free disk.
