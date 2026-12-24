<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordUsageRequest;
use App\Services\RecordUsage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class UsageController extends Controller
{
    public function __invoke(RecordUsageRequest $request, RecordUsage $recordUsage): JsonResponse
    {
        $data = $request->validated();
        $event = $recordUsage->record(
            $request->attributes->get('merchant')->id,
            (int) $data['customer_id'],
            (int) $data['units'],
            $data['idempotency_key'],
            CarbonImmutable::parse($data['occurred_at']),
        );

        // A retry has the same status and response body as the original acceptance.
        return response()->json(['data' => [
            'id' => $event->id,
            'customer_id' => $event->customer_id,
            'subscription_id' => $event->subscription_id,
            'billing_cycle_id' => $event->billing_cycle_id,
            'occurred_at' => $event->occurred_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'usage_date' => $event->usage_date->toDateString(),
            'units' => $event->units,
        ]], 201);
    }
}
