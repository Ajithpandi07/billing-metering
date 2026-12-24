<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Seed the repeatable local billing demonstration. */
    public function run(): void
    {
        $this->call(BillingDemoSeeder::class);
        $this->call(BillingAccountSeeder::class);
    }
}
