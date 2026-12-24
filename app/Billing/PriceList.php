<?php

namespace App\Billing;

use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** One cached list per merchant holding every plan and price version. */
class PriceList
{
    /** The latest effective version of each active plan. Effective dates are applied on read, never cached. */
    public function offered(int $merchant, CarbonImmutable $now, bool $fresh = false): Collection
    {
        return $this->hydrate($fresh ? $this->load($merchant) : $this->cached($merchant))
            ->filter(fn (PlanVersion $price) => $price->plan->active && $price->effective_from->lte($now))
            ->groupBy('plan_id')
            ->map(fn (Collection $versions) => $versions->sortByDesc('version')->first())
            ->sortBy('id')->values();
    }

    /** Give subscriptions their immutable price without a query per request. */
    public function attach(int $merchant, iterable $subscriptions): void
    {
        $prices = $this->hydrate($this->cached($merchant))->keyBy('id');
        foreach ($subscriptions as $subscription) {
            /** @var Subscription $subscription */
            $price = $prices->get($subscription->plan_version_id)
                ?? PlanVersion::forMerchant($merchant)->with('plan')->findOrFail($subscription->plan_version_id);
            $subscription->setRelation('planVersion', $price);
        }
    }

    /**
     * Drop the list once the change is visible to other connections. Replacing the generation, rather than
     * deleting the list, also discards a list that another request read before the commit and stores after it.
     */
    public static function invalidate(int $merchant): void
    {
        DB::afterCommit(function () use ($merchant): void {
            try {
                Cache::forever(self::generationKey($merchant), (string) Str::uuid());
            } catch (Throwable $exception) {
                // The price is saved. The expiry time bounds how long the old list can remain.
                report($exception);
            }
        });
    }

    private function cached(int $merchant): array
    {
        $key = self::generationKey($merchant);
        $generation = Cache::get($key);
        if ($generation === null) {
            Cache::add($key, (string) Str::uuid());
            $generation = Cache::get($key);
        }

        return Cache::remember("billing:prices:{$merchant}:{$generation}", config('billing.price_cache_seconds'), fn () => $this->load($merchant));
    }

    private static function generationKey(int $merchant): string
    {
        return "billing:prices:{$merchant}:generation";
    }

    /** Plain rows only, so a cached entry does not depend on model class internals. */
    private function load(int $merchant): array
    {
        $rows = fn (string $table) => DB::table($table)->where('merchant_id', $merchant)->orderBy('id')->get()
            ->map(fn ($row) => (array) $row)->all();

        return ['plans' => $rows('plans'), 'versions' => $rows('plan_versions')];
    }

    private function hydrate(array $list): Collection
    {
        $plans = collect($list['plans'])->map(fn (array $row) => (new Plan)->newFromBuilder($row))->keyBy('id');

        return collect($list['versions'])->map(fn (array $row) => (new PlanVersion)->newFromBuilder($row)
            ->setRelation('plan', $plans->get($row['plan_id'])));
    }
}
