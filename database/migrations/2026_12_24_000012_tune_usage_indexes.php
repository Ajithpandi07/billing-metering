<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Measured in docs/benchmark.md: totals are read from the index alone, with one index fewer per usage write. */
return new class extends Migration
{
    public function up(): void
    {
        // Add before dropping, because the foreign keys need an index at every step.
        Schema::table('usage_events', fn (Blueprint $table) => $table->index(
            ['merchant_id', 'customer_id', 'billing_cycle_id', 'usage_date', 'subscription_id', 'units'], 'usage_cycle_totals_idx'));
        Schema::table('usage_events', function (Blueprint $table) {
            $table->dropIndex('usage_cycle_reconcile_idx');
            $table->dropIndex('usage_customer_day_idx');
        });
        Schema::table('daily_usage_aggregates', fn (Blueprint $table) => $table->index(
            ['merchant_id', 'usage_date', 'customer_id', 'total_units', 'aggregated_at'], 'daily_usage_report_idx'));
        Schema::table('daily_usage_aggregates', fn (Blueprint $table) => $table->dropIndex('daily_usage_dashboard_idx'));
    }

    public function down(): void
    {
        Schema::table('usage_events', function (Blueprint $table) {
            $table->index(['merchant_id', 'customer_id', 'usage_date', 'id'], 'usage_customer_day_idx');
            $table->index(['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id', 'usage_date', 'id'], 'usage_cycle_reconcile_idx');
        });
        Schema::table('usage_events', fn (Blueprint $table) => $table->dropIndex('usage_cycle_totals_idx'));
        Schema::table('daily_usage_aggregates', fn (Blueprint $table) => $table->index(['merchant_id', 'usage_date', 'customer_id'], 'daily_usage_dashboard_idx'));
        Schema::table('daily_usage_aggregates', fn (Blueprint $table) => $table->dropIndex('daily_usage_report_idx'));
    }
};
