<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the customers table.
     */
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->string('external_reference', 100);
            $table->string('name', 150);
            $table->boolean('active')->default(true);
            $table->unique(['merchant_id', 'external_reference'], 'customers_merchant_reference_uq');
            $table->unique(['merchant_id', 'id'], 'customers_merchant_id_uq');
            $table->foreign('merchant_id', 'customers_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Remove the customers table.
     */
    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
