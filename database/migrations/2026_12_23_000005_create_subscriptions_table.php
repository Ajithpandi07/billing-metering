<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the subscriptions table.
     */
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('plan_version_id');
            $table->dateTime('starts_at', 6);
            $table->dateTime('ends_at', 6)->nullable();
            $table->unique(['merchant_id', 'customer_id', 'id'], 'subscriptions_merchant_customer_id_uq');
            $table->unique(['merchant_id', 'customer_id', 'starts_at'], 'subscriptions_customer_start_uq');
            $table->index(['merchant_id', 'customer_id', 'starts_at', 'ends_at'], 'subscriptions_period_idx');
            $table->index(['merchant_id', 'plan_version_id'], 'subscriptions_plan_version_idx');
            $table->foreign(['merchant_id', 'customer_id'], 'subscriptions_customer_fk')
                ->references(['merchant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['merchant_id', 'plan_version_id'], 'subscriptions_plan_version_fk')
                ->references(['merchant_id', 'id'])->on('plan_versions')->restrictOnDelete();
            $table->foreign('merchant_id', 'subscriptions_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Remove the subscriptions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
