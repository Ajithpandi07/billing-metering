<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the invoices table.
     */
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('customer_id');
            $table->foreignId('billing_cycle_id');
            $table->unsignedBigInteger('base_total_paise');
            $table->unsignedBigInteger('overage_total_paise');
            $table->unsignedBigInteger('total_paise');
            $table->dateTime('issued_at', 6);
            $table->unique(['merchant_id', 'customer_id', 'id'], 'invoices_merchant_customer_id_uq');
            $table->unique(['merchant_id', 'customer_id', 'billing_cycle_id'], 'invoices_cycle_uq');
            $table->index(['merchant_id', 'issued_at', 'id'], 'invoices_issued_idx');
            $table->foreign(['merchant_id', 'customer_id', 'billing_cycle_id'], 'invoices_cycle_fk')
                ->references(['merchant_id', 'customer_id', 'id'])->on('billing_cycles')->restrictOnDelete();
            $table->foreign('merchant_id', 'invoices_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
        });
    }

    /**
     * Remove the invoices table.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
