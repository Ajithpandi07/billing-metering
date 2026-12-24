<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the plan_versions table.
     */
    public function up(): void
    {
        Schema::create('plan_versions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('merchant_id');
            $table->foreignId('plan_id');
            $table->unsignedInteger('version');
            $table->unsignedBigInteger('base_price_paise');
            $table->unsignedBigInteger('included_units');
            $table->unsignedBigInteger('overage_rate_paise');
            $table->string('billing_interval', 16);
            $table->dateTime('effective_from', 6);
            $table->unique(['merchant_id', 'plan_id', 'version'], 'plan_versions_plan_version_uq');
            $table->unique(['merchant_id', 'id'], 'plan_versions_merchant_id_uq');
            $table->index(['merchant_id', 'plan_id', 'effective_from', 'id'], 'plan_versions_effective_idx');
            $table->foreign(['merchant_id', 'plan_id'], 'plan_versions_plan_fk')
                ->references(['merchant_id', 'id'])->on('plans')->restrictOnDelete();
            $table->foreign('merchant_id', 'plan_versions_merchant_fk')->references('id')->on('merchants')->restrictOnDelete();
            $table->dateTime('created_at', 6)->useCurrent();
        });
    }

    /**
     * Remove the plan_versions table.
     */
    public function down(): void
    {
        Schema::dropIfExists('plan_versions');
    }
};
