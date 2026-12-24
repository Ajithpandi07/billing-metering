# Stage 4B verification

All checks ran on disposable MySQL databases, never on the main demo database. The load benchmark and browser walkthrough came later; see [benchmark](benchmark.md) and [Stage 5](stage-5-verification.md).

## Automated tests

15 tests, 104 assertions, all passing on 24 December 2026. Two are framework examples; the other thirteen are in `tests/Feature/BillingWorkflowTest.php`:

| Area | Covered |
|---|---|
| Usage cap | Warnings at 80%, 100% and 110%, oversized batch refused whole, exact retry at the cap, usage resumes after an upgrade |
| Plan changes | Request, approval, rejection, stale or repeated decisions, access by other customers and merchants |
| Proration | Partial and full periods, zero, exact and extra units, rounding, leap year, two changes in one cycle |
| Invoicing | Two plan segments with waivers, running the job twice, credit notes, monthly to annual switch, customer with no usage |
| Aggregation | Rerun without double counting, late event, refusal once closing |
| Zero allowance | Metered with no cap or warnings |
| Scheduling | Missed period after an outage, one inconsistent customer, repeated dispatch |

## Defects found in the final review

Each was reproduced with a failing test before it was fixed.

| Defect | Effect | Fix |
|---|---|---|
| If the scheduler was down for a whole period and usage then arrived in a later one, the missed period was never created | That period was never billed | Opening the current cycle first creates any earlier missing ones (`app/Billing/Periods.php`) |
| An error renewing one customer aborted `billing:dispatch` | No later renewals and no invoices for any customer | Errors are handled per customer and logged, and the command exits with a failure status (`routes/console.php`) |
| The scheduler queued another invoice job every minute while the worker was off | Growing backlog; no duplicate invoices, because the job is retry-safe | One waiting job per cycle (`app/Jobs/IssueInvoice.php`) |

The outage fix also changes `POST /usage`: the first usage after a gap creates all missed periods. The usage verification script expected a single cycle in that case, so it now checks for unbroken coverage with exactly one current cycle.

## Real HTTP requests and queue worker

Run after the fixes, on a freshly migrated and seeded database:

| Step | Result |
|---|---|
| Use all 6,400 remaining units | 201 |
| One more unit | 409, `X-Usage-Remaining: 0` |
| Customer requests annual, merchant approves | Monthly cycle closed, annual cycle opened |
| Run the scheduler command twice with no worker | One invoice job waiting |
| Start the billing worker | One invoice for 110,001 paise, no failed jobs. The base fee and overage match a hand calculation |
| Credit the overage twice with the same key | One credit note of 34,720 paise; amount due 75,281 |

A retried command returns the same values, but MySQL may order the JSON fields differently from the first response.

`tests/Manual/verify_usage_http.py` also passed in full on a separate database.

## Earlier concurrency checks

Run before the final review and not repeated since; the code they exercise was not changed:

- Four simultaneous requests for the last available unit: one 201, three 409, each warning stored once.
- Approving and rejecting the same request at the same time: one 200, one 409.
- The same invoice job executed twice by a real worker: one invoice.
