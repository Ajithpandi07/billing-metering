<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('merchant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->nullable();
            $table->foreign(['merchant_id', 'customer_id'], 'user_owner_fk')->references(['merchant_id', 'id'])->on('customers')->restrictOnDelete();
            $table->char('token_digest', 64)->nullable()->unique();
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->unsignedBigInteger('upgrade_eligible_paise')->default(0);
        });

        Schema::create('plan_changes', function (Blueprint $table) {
            $this->owner($table);
            $this->segment($table, 'subscription_id', 'change_old');
            $this->segment($table, 'new_subscription_id', 'change_new', true);
            $table->foreignId('plan_version_id');
            $table->foreign(['merchant_id', 'plan_version_id'], 'change_price_fk')->references(['merchant_id', 'id'])->on('plan_versions');
            $table->string('status', 16);
            $table->boolean('pending_slot')->nullable();
            $table->unique(['merchant_id', 'customer_id', 'pending_slot'], 'one_pending_change');
            $table->index(['merchant_id', 'status', 'id'], 'merchant_decisions');
            $table->string('requested_by');
            $table->string('decided_by')->nullable();
            $table->string('reason', 500)->nullable();
            $table->boolean('waive_upgrade')->default(false);
            $table->boolean('waive_overage')->default(false);
            $table->boolean('waive_new_overage')->default(false);
            $table->dateTime('requested_at', 6);
            $table->dateTime('decided_at', 6)->nullable();
        });

        Schema::create('usage_meters', function (Blueprint $table) {
            $this->bucket($table, 'meter');
            $table->unsignedBigInteger('units')->nullable();
            $table->unique(['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id'], 'meter_segment');
        });
        Schema::create('usage_warnings', function (Blueprint $table) {
            $this->bucket($table, 'warning');
            $table->unsignedTinyInteger('threshold');
            $table->unsignedBigInteger('units');
            $table->unsignedBigInteger('allowance');
            $table->dateTime('created_at', 6);
            $table->unique(['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id', 'threshold'], 'warning_threshold');
        });

        Schema::create('invoice_adjustments', function (Blueprint $table) {
            $this->owner($table);
            $this->segment($table, 'subscription_id', 'adjustment');
            $table->foreignId('invoice_id');
            $table->foreign(['merchant_id', 'customer_id', 'invoice_id'], 'adjustment_invoice_fk')->references(['merchant_id', 'customer_id', 'id'])->on('invoices');
            $table->string('kind', 16);
            $table->string('source', 16);
            $table->unsignedBigInteger('amount_paise');
            $table->string('actor');
            $table->string('reason', 500);
            $table->dateTime('created_at', 6);
            $table->unique(['merchant_id', 'customer_id', 'invoice_id', 'subscription_id', 'kind'], 'one_adjustment_per_charge');
        });
        Schema::create('billing_commands', function (Blueprint $table) {
            $this->owner($table);
            $table->char('command_key', 64)->unique();
            $table->char('payload_hash', 64);
            $table->json('result');
            $table->dateTime('created_at', 6);
        });
    }

    private function owner(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('merchant_id');
        $table->foreignId('customer_id');
        $table->foreign(['merchant_id', 'customer_id'])->references(['merchant_id', 'id'])->on('customers')->restrictOnDelete();
    }

    private function segment(Blueprint $table, string $column, string $label, bool $nullable = false): void
    {
        $table->foreignId($column)->nullable($nullable);
        $table->foreign(['merchant_id', 'customer_id', $column], $label.'_sub_fk')->references(['merchant_id', 'customer_id', 'id'])->on('subscriptions');
    }

    private function bucket(Blueprint $table, string $label): void
    {
        $this->owner($table);
        $this->segment($table, 'subscription_id', $label);
        $table->foreignId('billing_cycle_id');
        $table->foreign(['merchant_id', 'customer_id', 'billing_cycle_id'], $label.'_cycle_fk')->references(['merchant_id', 'customer_id', 'id'])->on('billing_cycles');
    }

    public function down(): void
    {
        foreach (['billing_commands', 'invoice_adjustments', 'usage_warnings', 'usage_meters', 'plan_changes'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('invoice_items', fn (Blueprint $table) => $table->dropColumn('upgrade_eligible_paise'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign('user_owner_fk');
            $table->dropForeign(['merchant_id']);
            $table->dropColumn(['customer_id', 'merchant_id', 'token_digest']);
        });
    }
};
