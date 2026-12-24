# Stage 4B — plan changes, usage limits and invoices

**Approved and implemented.** This is the plan as approved, kept as a record of the decisions. See the README for current behavior. The owner later chose to skip the browser walkthrough.

The intended walkthrough is a customer requesting a change, a merchant reviewing it, and both opening the same itemized invoice. Browser and API actions share authorization, calculations and transactions. It sets defaults for details left open in the interview.

## What each person can do

| Action | Customer | Merchant |
|---|---|---|
| View current plan, usage, warnings and invoice history | Own account | Any customer belonging to the merchant |
| Request a plan change and follow its status | Own account | Can change a plan directly |
| Approve or reject a request | No | Yes, with a reason on rejection |
| Waive an upgrade fee or overage | No | Independently, with a recorded reason |
| See an itemized estimate and the issued invoice | Own account | Own customers |

Use separate seeded user accounts for browser sessions, with CSRF protection. Bind each user to a merchant and, for customer roles, a single customer. Continue merchant API-key authentication for merchant operations. Give customers separate, revocable, hashed personal tokens restricted to their own account. Resolve identity from credentials and enforce policies on every action. Keep the existing local fixture viewer separate from these authenticated screens.

## Business rules

- Show the customer the new price, included units, effective date assumption and estimate before submitting. Show the merchant a fresh calculation at approval, since time and usage may have changed. One pending request per customer. Rejection records the reason and leaves the current plan active. A direct merchant change supersedes a pending request. Reject a repeated or stale decision without creating additional plan periods.
- A change takes effect at the transaction's UTC approval or direct-change timestamp. Close the previous subscription and open the new period atomically, referencing the exact plan version. At the boundary the new plan owns usage. Monthly-to-monthly and annual-to-annual changes share the current invoice. A change of billing interval closes and invoices the old cycle, then starts a new calendar-aligned cycle immediately. Old pricing remains attached to prior periods.
- Warn both parties in the browser and expose warnings in the API at 80%, 100% and 110% of the segment's applicable included units. Record each crossing once per cycle, subscription segment and threshold. Emit every crossed threshold for an accepted batch. Above 100% the plan's overage rate applies. The hard limit is floor(110% of included units). Refuse a batch exceeding the remaining capacity in full, returning a usage-limit error and remaining units. A rejected oversized batch does not claim the threshold was reached. At the limit block new positive usage until renewal or an approved plan change. A fee waiver does not increase the limit. For zero included units, propose explicitly metered pay-as-you-go with no percentage thresholds because no percentage can be computed.
- Check capacity synchronously inside the usage transaction using a merchant/customer/cycle/subscription counter initialized from existing events. Lock the same counter for simultaneous requests, detect exact replays first, and roll back counter and warning changes on failure. Daily aggregates remain the reporting source. A usage recorder can stop the service only when the caller checks acceptance before providing the units. Already consumed usage requires a separate metering policy.
- The provisional allowance uses the subscription period through the planned cycle end. Early plan changes may reduce the final prorated allowance, so show any resulting overage before approval. Preserve accepted events and never retroactively reject them. Review same-day changes, late events and newly shortened periods in tests.
- Merchant can waive either or both of (a) the positive difference between new and previous base price for the remaining same-interval period and (b) overage for selected invoice segments. For different billing intervals, show separate base charges and allow overage waivers; no automatic comparison of monthly and annual base prices. Show gross charges, separate negative adjustments and net payable. Waiver reasons and actors are recorded; cap each adjustment at its eligible outstanding amount. Issued invoices remain immutable. Later waivers create linked credit notes. No cash refunds or payment gateway in this stage.

## Delivery order and review checks

1. **Identity and requests.** Add new ordered migrations for account ownership, scoped credentials, change requests, decision history and waiver authorizations. Share policies and services across browser and API. Verify two merchants and two customers cannot see or act on one another's records.
2. **Plan transitions and limits.** Lock customer then billing cycle consistently with ingestion; enforce one effective entitlement per instant and handle concurrent decisions. Add usage counters and threshold notifications. Verify direct changes, approval, rejection, retries, a batch crossing multiple warnings, simultaneous near-limit requests and an upgrade after blocking.
3. **Billing and credits.** Isolate money calculations in a deterministic calculator. Use UTC calendar boundaries and integer paise. Prorate base charges half-up and allowances down by the active fraction of the nominal period, including fractional days. For each segment charge max(0, actual units minus prorated allowance) times its assigned rate. Preserve immutable price snapshots. Close due cycles in queued chunks, lock out new usage, reconcile raw usage even with a delayed aggregation worker, and issue one invoice per cycle with retry-safe items and adjustments. Schedule recovery of closing cycles and include customers with no usage. Test zero, exact allowance, overage, mid-cycle starts, upgrade, downgrade, annual/leap boundaries, late usage, waiver limits and job retries.
4. **Browser and API walkthrough.** Customer sees plan comparison, request history, warnings, current estimate and invoice detail. Merchant sees pending requests, direct changes, decision controls, waivers and invoice history. API actions include POST /me/plan-change-requests, GET /me/plan-change-requests, GET /plan-change-requests, POST /plan-change-requests/{id}/approve or /reject, POST /customers/{id}/plan-changes, GET /me/usage, GET /customers/{id}/usage, GET /invoices and GET /invoices/{id}, POST /invoices/{id}/credits and a plan listing scoped to the caller. Reuse the same authorization and idempotency rules for commands. Show warnings and charge estimates with their calculation time. Provide a local way to demonstrate cycle close using a disposable due cycle.
5. **Review.** Run the browser workflow and API calls on isolated demo data, compare itemized invoices to hand calculations, and verify both roles see identical amounts. Document assumptions, exact prompts and evidence. Pause before Stage 5 (pricing cache and dashboard).

## Walkthrough examples

- **Limit and waiver:** 1,000 included units, ₹0.10 per extra unit. At 800, 1,000 and 1,100 units show warnings. The 1,101st unit is declined. The 100 extra units cost ₹10. Waiving ₹10 leaves the original base charge and 1,100 recorded units.
- **Mid-cycle upgrade:** In a 30-day month, Basic ₹1,000 for the first 15 days and Pro ₹1,400 for the final 15 days produce ₹500 + ₹700 in base charges. A ₹200 upgrade waiver reduces the base due to ₹1,000. If there is also ₹10 of overage, waiving only the overage leaves ₹1,200; applying both leaves ₹1,000.
- **Rejection:** A pending request keeps the old price. The merchant rejects with a reason, the customer sees that reason, and no subscription segment or invoice change is created.

This stage adds approval and warning workflows beyond the minimum brief. Finish the required billing calculator, queued invoice path and tests before adding extra presentation polish.
