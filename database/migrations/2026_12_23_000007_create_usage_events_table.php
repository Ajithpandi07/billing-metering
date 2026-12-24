<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the usage_events table.
     */
    public function up(): void
    {
        Schema::create('usage_events', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('subscription_id');
            $table->foreignId('billing_cycle_id');
            $table->string('idempotency_key', 100)->charset('ascii')->collation('ascii_bin');
            $table->char('payload_hash', 64)->charset('ascii')->collation('ascii_bin');
            $table->dateTime('occurred_at', 6);
            $table->date('usage_date');
            $table->unsignedBigInteger('units');
            $table->unique(['merchant_id', 'idempotency_key'], 'usage_merchant_key_uq');
            $table->index(['merchant_id', 'customer_id', 'usage_date', 'id'], 'usage_customer_day_idx');
            $table->index(['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id', 'usage_date', 'id'], 'usage_cycle_reconcile_idx');
            $table->index(['merchant_id', 'customer_id', 'subscription_id'], 'usage_subscription_idx');
            $table->foreign(['merchant_id', 'customer_id', 'subscription_id'], 'usage_subscription_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign(['merchant_id', 'customer_id', 'billing_cycle_id'], 'usage_cycle_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('billing_cycles')->restrictOnDelete();
            $table->foreign('merchant_id', 'usage_events_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
        });
    }

    /**
     * Remove the usage_events table.
     */
    public function down(): void
    {
        Schema::dropIfExists('usage_events');
    }
};
