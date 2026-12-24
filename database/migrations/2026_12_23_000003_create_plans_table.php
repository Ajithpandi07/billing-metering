<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the plans table.
     */
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->string('name', 150);
            $table->boolean('active')->default(true);
            $table->unique(['merchant_id', 'id'], 'plans_merchant_id_uq');
            $table->foreign('merchant_id', 'plans_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Remove the plans table.
     */
    public function down(): void
    {
        Schema::dropIfExists('plans');
    }
};
