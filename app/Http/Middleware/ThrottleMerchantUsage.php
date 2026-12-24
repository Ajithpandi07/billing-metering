<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Redis\Limiters\DurationLimiter;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\Response;

class ThrottleMerchantUsage
{
    private const LIMIT = 120;

    /** Admit requests atomically within a shared 60-second window for this API key. */
    public function handle(Request $request, Closure $next): Response
    {
        $merchant = $request->attributes->get('merchant');
        $limiter = new DurationLimiter(
            Redis::connection('cache'),
            'usage-rate:'.$merchant->api_key_hash,
            self::LIMIT,
            60,
        );

        try {
            $allowed = $limiter->acquire();
        } catch (\RedisException $exception) {
            report($exception);

            return response()->json(['message' => 'Usage rate limiter is temporarily unavailable.'], 503);
        }

        $headers = [
            'X-RateLimit-Limit' => (string) self::LIMIT,
            'X-RateLimit-Remaining' => (string) $limiter->remaining,
        ];

        if (! $allowed) {
            $headers['Retry-After'] = (string) max(1, $limiter->decaysAt - time());

            return response()->json(['message' => 'Too many usage requests.'], 429, $headers);
        }

        $response = $next($request);
        $response->headers->add($headers);

        return $response;
    }
}
