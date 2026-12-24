<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the invoice_items table.
     */
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('invoice_id');
            $table->foreignId('subscription_id');
            $table->dateTime('period_starts_at', 6);
            $table->dateTime('period_ends_at', 6);
            $table->unsignedBigInteger('base_price_paise');
            $table->unsignedBigInteger('included_units');
            $table->unsignedBigInteger('overage_rate_paise');
            $table->unsignedBigInteger('prorated_base_paise');
            $table->unsignedBigInteger('prorated_included_units');
            $table->unsignedBigInteger('actual_units');
            $table->unsignedBigInteger('overage_units');
            $table->unsignedBigInteger('overage_amount_paise');
            $table->unsignedBigInteger('line_total_paise');
            $table->unique(['merchant_id', 'customer_id', 'invoice_id', 'subscription_id'], 'invoice_items_segment_uq');
            $table->index(['merchant_id', 'customer_id', 'subscription_id'], 'invoice_items_subscription_idx');
            $table->foreign(['merchant_id', 'customer_id', 'invoice_id'], 'invoice_items_invoice_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->foreign(['merchant_id', 'customer_id', 'subscription_id'], 'invoice_items_subscription_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions')->restrictOnDelete();
            $table->foreign('merchant_id', 'invoice_items_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
        });
    }

    /**
     * Remove the invoice_items table.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
    }
};
