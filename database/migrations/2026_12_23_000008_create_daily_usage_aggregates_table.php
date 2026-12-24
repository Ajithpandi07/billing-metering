<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the daily_usage_aggregates table.
     */
    public function up(): void
    {
        Schema::create('daily_usage_aggregates', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('billing_cycle_id');
            $table->foreignId('subscription_id');
            $table->date('usage_date');
            $table->unsignedBigInteger('total_units');
            $table->unsignedBigInteger('event_count');
            $table->dateTime('aggregated_at', 6);
            $table->unique(['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id', 'usage_date'], 'daily_usage_bucket_uq');
            $table->index(['merchant_id', 'usage_date', 'customer_id'], 'daily_usage_dashboard_idx');
            $table->index(['merchant_id', 'customer_id', 'subscription_id'], 'daily_usage_subscription_idx');
            $table->foreign(['merchant_id', 'customer_id', 'subscription_id'], 'daily_usage_subscription_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['merchant_id', 'customer_id', 'billing_cycle_id'], 'daily_usage_cycle_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('billing_cycles')->restrictOnDelete();
            $table->foreign('merchant_id', 'daily_usage_aggregates_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Remove the daily_usage_aggregates table.
     */
    public function down(): void
    {
        Schema::dropIfExists('daily_usage_aggregates');
    }
};
