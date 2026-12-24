# Usage API

## Drafting the implementation prompt (Claude Code)

```text
give me this promt with humanized promt like know word errore like me



Implement the usage recording API with merchant API-key authentication, tenant isolation, request validation, idempotency and rate limiting.

Ensure concurrent requests cannot double-count usage. Return the original successful result for an exact retry and HTTP 409 when an idempotency key is reused with different data.

Apply the approved subscription and billing-cycle rules, including late usage handling. Limit requests to 120 per minute per merchant API key.

Verify the endpoint using real HTTP requests against the local application, including duplicate requests, invalid customers, cross-tenant requests and rate limiting.

Record this prompt verbatim and stop after completing this stage for my review.
```

```text
better to remove the claude code file over there as it is not needed i feel
```

```text
can you give that promt with humaizeds prompt?
```

## Implementation prompt (verbatim)

```text
ok now lets bbuilds the POST /usage api

 merchant logs in with api key, and shoould only see their own customers
 validate whatever comes in
 if same isdempotency key comes again witth same data, give back the same result, dont count it twice. same key but different data -> 409
 two requessts at same time also should ntot double count
 follow the billing cycle rules we agreefd, late usage only allowed while cycle is open
 rate limit 120 per min perr api key

test it with reaal http calls on local. try duplicate request, wrong customer, other merchants customer, and hitting the rate limit
```

## Side session (Claude Code)

```text
can you check the promts log? based on the current logs how you rated the developer for the seniour laravel developer role?
```

## Prompt log corrections

```text
can youo correct the spping the file? alsp what is next seems not rihgt in the oromts log right?

/home/support/projects/billing-metering/prompts/04-usage-api.md
```

```text
i can see duplicates promts dont log this promt also remove this as well

/home/support/projects/billing-metering/prompts/04-usage-api.md
```

```text
cotinue add after this  message to that promt usage api-md file skip this promt
```

## API protection review

```text
is the all the APIs are protected? or open?
```

## Side session (Claude Code)

```text
is that asking agent for handover is good to add logs?
```

## Handover

```text
okay give me complete handover and tell me what are all the things are done based on the project plan and what is needs to be done as well
```

```text
give me resue session id to continue
```
