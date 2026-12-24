# Usage API verification

Verified on the local machine using PHP 8.2.32, Laravel 12.78.0, MySQL 5.7.29, Redis and a separate multi-worker PHP HTTP server on port 8091. The test database was freshly migrated and seeded, and the verification server used a separate Redis prefix. The main demo application remained on port 8090.

| Scenario | Observed result |
|---|---|
| Missing/invalid key | 401 |
| Missing idempotency key, negative/fractional/boolean units, future/invalid date, unexpected merchant field | 422 |
| Unknown or different merchant's customer | 404 |
| Late usage in an open cycle | 201 |
| Exact retry and equivalent UTC timestamp | 201, identical response, one raw event |
| Same key with changed units | 409, original preserved |
| 16 simultaneous identical requests | All 201, identical responses, one row |
| Two simultaneous conflicting payloads | 201 and 409, one row |
| New usage in invoiced or closing cycle | 409 |
| Exact replay in invoiced or closing cycle | 201, original row |
| Missing historical cycle | 409 |
| Eight simultaneous first-use requests with a missing current cycle | All 201, one current cycle and one event. Since 24 December, earlier unbilled periods are also created: 24 contiguous months in the test |
| Same idempotency key across merchants | Independent events |
| Rate limit | 120 requests accepted, 121st returned 429 with Retry-After; one event for repeated key |
| Independent API-key rate windows | Other merchant accepted while second merchant was limited |

The final rate-limit burst took 4.29 seconds. This is a functional rate-limiting test, not a throughput or 5M-row benchmark. The disposable database started with 1,172 source events and finished with 1,178, exactly six new unique events. The main demo database remained at 1,172 events. The disposable database and server were removed after testing. The local demo page and live local API authentication check continued to return HTTP 200 and 401 respectively.

Reproduce with `tests/Manual/verify_usage_http.py` and the disposable setup documented in the README. Repeated on 24 December 2026 after the Stage 4B changes, with all checks passing; the rate-limit burst took 4.05 seconds. For aggregation and billing, see [Stage 4B verification](stage-4b-verification.md).
