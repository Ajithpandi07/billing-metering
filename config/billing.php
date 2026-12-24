<?php

return [
    // A cycle that ends on schedule stays open this long for usage that arrives late.
    'late_usage_grace_minutes' => (int) env('BILLING_LATE_USAGE_GRACE_MINUTES', 60),

    // Backstop only: price changes invalidate the cached list as soon as they commit.
    'price_cache_seconds' => (int) env('BILLING_PRICE_CACHE_SECONDS', 600),

    // The merchant dashboard can be this old. Its as_of time shows when it was calculated.
    'dashboard_cache_seconds' => (int) env('BILLING_DASHBOARD_CACHE_SECONDS', 60),
];
