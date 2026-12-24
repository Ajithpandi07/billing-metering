<?php

namespace App\Http\Middleware;

use App\Models\Merchant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMerchant
{
    /** Authenticate the merchant by an opaque API key, storing only its resolved identity in the request. */
    public function handle(Request $request, Closure $next): Response
    {
        $keys = $request->headers->all('X-API-Key');
        $key = $keys[0] ?? '';
        if (count($keys) !== 1 || ! preg_match('/\A[\x21-\x7e]{24,128}\z/', $key)) {
            return response()->json(['message' => 'A valid merchant API key is required.'], 401);
        }

        $merchant = Merchant::query()
            ->where('api_key_hash', hash('sha256', $key))
            ->where('active', true)
            ->first(['id', 'api_key_hash']);

        if ($merchant === null) {
            return response()->json(['message' => 'A valid merchant API key is required.'], 401);
        }

        $request->attributes->set('merchant', $merchant);

        return $next($request);
    }
}
