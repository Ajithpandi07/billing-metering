<?php

namespace App\Http\Middleware;

use App\Billing\BillingActor;
use App\Models\Merchant;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveBillingActor
{
    /** The API never inherits a browser session; the portal never accepts a posted identity. */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('portal', 'portal/*')) {
            $actor = BillingActor::user($request->user());
        } elseif ($request->headers->has('X-API-Key')) {
            abort_if($request->headers->has('Authorization'), 401, 'Use one credential.');

            return app(AuthenticateMerchant::class)->handle($request, function ($request) use ($next) {
                $id = $request->attributes->get('merchant')->id;
                $request->attributes->set(BillingActor::class, new BillingActor($id, null, 'merchant-key:'.$id));

                return $next($request);
            });
        } else {
            $token = $request->bearerToken();
            abort_unless($token && strlen($token) >= 24 && strlen($token) <= 128, 401, 'A billing credential is required.');
            $user = User::whereNotNull('merchant_id')->whereNotNull('customer_id')->where('token_digest', hash('sha256', $token))->first();
            abort_unless($user, 401, 'Invalid customer token.');
            $actor = BillingActor::user($user);
        }
        abort_unless(Merchant::whereKey($actor->merchantId)->where('active', true)->exists(), 403, 'Merchant unavailable.');
        if ($actor->customerId !== null) {
            abort_unless($actor->customers()->exists(), 403, 'Customer unavailable.');
        }
        $request->attributes->set(BillingActor::class, $actor);

        return $next($request);
    }
}
