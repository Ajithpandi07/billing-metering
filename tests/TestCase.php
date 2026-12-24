<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** Never touch the demo data: billing tests run only on a seeded database named for testing, inside a transaction. */
    protected function useDisposableDatabase(): void
    {
        if (! str_starts_with(DB::connection()->getDatabaseName(), 'billing_metering_test')) {
            $this->markTestSkipped('Use a seeded disposable MySQL database named billing_metering_test*.');
        }
        DB::beginTransaction();
    }
}
