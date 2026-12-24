<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the billing_cycles table.
     */
    public function up(): void
    {
        Schema::create('billing_cycles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->dateTime('starts_at', 6);
            $table->dateTime('ends_at', 6);
            $table->dateTime('nominal_starts_at', 6);
            $table->dateTime('nominal_ends_at', 6);
            $table->string('billing_interval', 16);
            $table->string('status', 16)->default('open');
            $table->dateTime('closed_at', 6)->nullable();
            $table->unique(['merchant_id', 'customer_id', 'id'], 'cycles_merchant_customer_id_uq');
            $table->unique(['merchant_id', 'customer_id', 'starts_at'], 'cycles_customer_start_uq');
            $table->index(['status', 'ends_at', 'id'], 'cycles_due_idx');
            $table->foreign(['merchant_id', 'customer_id'], 'cycles_customer_fk')
                ->references(['merchant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign('merchant_id', 'billing_cycles_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Remove the billing_cycles table.
     */
    public function down(): void
    {
        Schema::dropIfExists('billing_cycles');
    }
};
