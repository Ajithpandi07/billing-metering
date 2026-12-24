# Stage 5 verification

Run on 24 December 2026 on scratch databases. For performance, see [benchmark](benchmark.md).

## Automated tests

The suite passes; see the README for current counts. Tests added in this stage:

| Test | Covers |
|---|---|
| Grace hour | Usage for the last second of the month accepted at 00:59:59 and billed; invoice queued at 01:00:00; refused after closing |
| Dashboard metrics | Hand-calculated top customers, projection stopped at the cap, waived overage, exactly 50% drop excluded, 100% drop included, inactive customer excluded |
| Usage status | Heavy, growing, steady, dropping and new, including the 20% boundary |
| First of the month | No comparison or projection |
| Access | 401 without a credential, 404 for another merchant, 403 for a customer |
| Query count | Same number of queries for one and nine customers |
| Price cache | No queries on a repeat read, no change before commit, new price straight after commit, existing subscriber keeps the old price, deactivated plan disappears |

## Real server and Redis

| Check | Result |
|---|---|
| Top five and churn risk against separate SQL on raw events | Identical |
| Projected overage for Alpha | 168,000 paise. By hand: Kaveri Logistics 15,300 × 10 + Pixel Print Studio 1,500 × 10. Both seeded customers are already above the cap, so their accepted usage is used |
| New price added by a separate process | Shown by the next `GET /plans` request |
| Dashboard page | Rendered in headless Chrome at desktop and phone widths |
| `tests/Manual/verify_usage_http.py` | All checks passed after the usage path changed |

## Browser walkthrough

Run on 24 December 2026 in headless Chrome, with real clicks and typing, on a separate freshly seeded database. All checks passed on the final run, with no browser script errors and no failed jobs.

| Flow | Checked |
|---|---|
| Sign in | Wrong password, customer and merchant landing pages, sign-out |
| Request and reject | Preview, waiting notice, notice on the merchant dashboard, reason required, reason shown to the customer |
| Request and approve | Waiver without a reason refused, switch to annual, invoice issued by the queue worker |
| Overage and credit | Blocked customer, direct plan change, one credit per charge, amount due reduced |
| Privacy | Other customers' pages and invoices, other merchants' invoices, API token replacement |
| Layout | Customer, review, invoice and dashboard pages at 390 px wide |

The first run led to these fixes: the dashboard did not mention waiting requests, invoice dates were raw timestamps, the missing-reason message was unclear, and the 403 and 404 pages had no way back.

## Customer outlook

Added after the walkthrough, on 24 December 2026.

- **Automated:** `OutlookTest` checks run-out dates, the likely bill, plan costs, the waiver case, the first day, and that a customer page shows only that customer's usage, against hand-calculated values.
- **Browser:** the walkthrough above was repeated and passed. New checks covered the forecast, the link to the plan preview, the chart hover, phone width, the invoice PDF, and the page of every seeded Alpha customer.
