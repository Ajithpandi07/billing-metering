<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Create the merchants table.
     */
    public function up(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 150);
            $table->char('api_key_hash', 64)->charset('ascii')->collation('ascii_bin');
            $table->boolean('active')->default(true);
            $table->unique('api_key_hash', 'merchants_api_key_hash_uq');
            $table->dateTime('created_at', 6)->useCurrent();
            $table->dateTime('updated_at', 6)->nullable();
        });
    }

    /**
     * Remove the merchants table.
     */
    public function down(): void
    {
        Schema::dropIfExists('merchants');
    }
};
