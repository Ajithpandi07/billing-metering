<?php

/**
 * Load benchmark against the real schema and application services. See docs/benchmark.md.
 *
 *   php tests/Benchmark/run.php seed --events=5000000 --customers=10000 --merchants=20
 *   php tests/Benchmark/run.php measure
 *
 * Refuses any database whose name does not start with billing_metering_benchmark_.
 */

use App\Billing\Dashboard;
use App\Billing\InvoiceCalculator;
use App\Jobs\AggregateUsageDay;
use App\Jobs\IssueInvoice;
use App\Services\RecordUsage;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
ini_set('memory_limit', '512M');

if (! str_starts_with(DB::connection()->getDatabaseName(), 'billing_metering_benchmark_')) {
    fwrite(STDERR, "Refusing to run: use a billing_metering_benchmark_* database.\n");
    exit(1);
}

$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/\A--([a-z-]+)=(.+)\z/', $argument, $match)) {
        $options[$match[1]] = $match[2];
    }
}
$option = fn (string $name, $default = null) => $options[$name] ?? $default;

function say(string $label, array|string $value): void
{
    echo str_pad($label, 34).(is_array($value) ? json_encode($value) : $value)."\n";
}

function timed(callable $work): float
{
    $start = hrtime(true);
    $work();

    return (hrtime(true) - $start) / 1e6;
}

/** Latency summary in milliseconds. */
function summary(array $times): array
{
    sort($times);
    $at = fn (float $share) => $times === [] ? null : round($times[(int) min(count($times) - 1, floor($share * count($times)))], 1);

    return ['n' => count($times), 'p50_ms' => $at(.5), 'p95_ms' => $at(.95), 'p99_ms' => $at(.99), 'max_ms' => $at(1)];
}

/** Run copies of one worker command at once and merge their JSON output. */
function parallel(int $processes, array $arguments): array
{
    $running = [];
    for ($index = 0; $index < $processes; $index++) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', ...$arguments, "--worker={$index}", "--of={$processes}"], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes);
        $running[] = [$process, $pipes[1]];
    }
    $merged = ['times' => [], 'errors' => [], 'seconds' => 0];
    foreach ($running as [$process, $pipe]) {
        $result = json_decode(stream_get_contents($pipe), true);
        proc_close($process);
        $merged['times'] = array_merge($merged['times'], $result['times']);
        $merged['errors'] = array_merge($merged['errors'], $result['errors']);
        $merged['seconds'] = max($merged['seconds'], $result['seconds']);
    }

    return $merged;
}

function rate(array $result): array
{
    return ['per_second' => round(count($result['times']) / max(.001, $result['seconds']), 1)] + summary($result['times'])
        + ['errors' => count($result['errors']), 'first_error' => $result['errors'][0] ?? null];
}

$command = $argv[1] ?? '';

if ($command === 'seed') {
    $events = (int) $option('events', 5000000);
    $customers = (int) $option('customers', 10000);
    $merchants = (int) $option('merchants', 20);
    abort_if(DB::table('merchants')->exists(), 409, 'Seed an empty, migrated database.');
    DB::statement('SET SESSION foreign_key_checks=0, unique_checks=0');
    $step = 500000;

    DB::statement('CREATE TABLE bench_numbers (n INT UNSIGNED PRIMARY KEY)');
    foreach (array_chunk(range(0, 999), 500) as $chunk) {
        DB::table('bench_numbers')->insert(array_map(fn ($n) => ['n' => $n], $chunk));
    }
    $numbers = '(SELECT a.n * 1000 + b.n AS n FROM bench_numbers a CROSS JOIN bench_numbers b WHERE a.n * 1000 + b.n < {limit}) x';
    $upTo = fn (int $limit) => str_replace('{limit}', (string) $limit, $numbers);

    // The first merchant is large: a fifth of all customers, including the busiest ones.
    $large = intdiv($customers, 5);
    $owner = fn (string $c) => "IF({$c} <= {$large}, 1, 2 + {$c} % ".($merchants - 1).')';
    $allowance = max(1000, intdiv($events * 5, $customers));
    DB::statement("INSERT INTO merchants (id, name, api_key_hash, active) SELECT n + 1, CONCAT('Merchant ', n + 1), SHA2(CONCAT('bench-', n), 256), 1 FROM {$upTo($merchants)}");
    DB::statement("INSERT INTO plans (id, merchant_id, name, active) SELECT n + 1, n + 1, 'Standard', 1 FROM {$upTo($merchants)}");
    DB::statement("INSERT INTO plan_versions (id, merchant_id, plan_id, version, base_price_paise, included_units, overage_rate_paise, billing_interval, effective_from)
        SELECT n + 1, n + 1, n + 1, 1, 100000, IF(n = 0, {$allowance}, 1000000000), 10, 'monthly', '2026-11-01' FROM {$upTo($merchants)}");
    DB::statement("INSERT INTO customers (id, merchant_id, external_reference, name, active) SELECT n + 1, {$owner('(n + 1)')}, CONCAT('c', n + 1), CONCAT('Customer ', n + 1), 1 FROM {$upTo($customers)}");
    DB::statement("INSERT INTO subscriptions (id, merchant_id, customer_id, plan_version_id, starts_at) SELECT id, merchant_id, id, merchant_id, '2026-11-01' FROM customers");
    DB::statement("INSERT INTO billing_cycles (id, merchant_id, customer_id, starts_at, ends_at, nominal_starts_at, nominal_ends_at, billing_interval, status)
        SELECT id, merchant_id, id, '2026-11-01', '2026-12-01', '2026-11-01', '2026-12-01', 'monthly', IF(id % 10 = 0, 'closing', 'invoiced') FROM customers");
    DB::statement("INSERT INTO billing_cycles (id, merchant_id, customer_id, starts_at, ends_at, nominal_starts_at, nominal_ends_at, billing_interval, status)
        SELECT {$customers} + id, merchant_id, id, '2026-12-01', '2027-01-01', '2026-12-01', '2027-01-01', 'monthly', 'open' FROM customers");

    // Bulk load without secondary indexes, then restore exactly what the migration created.
    $definition = DB::selectOne('SHOW CREATE TABLE usage_events')->{'Create Table'};
    preg_match_all('/^\s+((?:UNIQUE KEY|KEY|CONSTRAINT) .+?),?$/m', $definition, $parts);
    $drop = $add = ['key' => [], 'constraint' => []];
    foreach ($parts[1] as $part) {
        preg_match('/`([^`]+)`/', $part, $name);
        $kind = str_starts_with($part, 'CONSTRAINT') ? 'constraint' : 'key';
        $drop[$kind][] = 'DROP '.($kind === 'key' ? 'KEY' : 'FOREIGN KEY')." `{$name[1]}`";
        $add[$kind][] = "ADD {$part}";
    }
    DB::statement('ALTER TABLE usage_events '.implode(', ', $drop['constraint']));
    DB::statement('ALTER TABLE usage_events '.implode(', ', $drop['key']));

    $load = 0;
    for ($offset = 0; $offset < $events; $offset += $step) {
        $count = min($step, $events - $offset);
        // Squaring the random number gives a few very busy customers. LIMIT stops MySQL re-evaluating RAND().
        $load += timed(fn () => DB::statement("INSERT INTO usage_events (merchant_id, customer_id, subscription_id, billing_cycle_id, idempotency_key, payload_hash, occurred_at, usage_date, units)
            SELECT {$owner('c')}, c, c, IF(s >= 2592000, {$customers} + c, c), MD5({$offset} + n), SHA2({$offset} + n, 256),
                '2026-11-01' + INTERVAL s SECOND, DATE('2026-11-01' + INTERVAL s SECOND), 1 + (n % 20)
            FROM (SELECT n, 1 + FLOOR({$customers} * POW(RAND(), 2)) AS c, FLOOR(RAND() * 4579200) AS s FROM {$upTo($count)} LIMIT {$count}) t"));
        if (($offset / $step) % 10 === 9) {
            say('loaded', number_format($offset + $count).' events, '.round($load / 1000).' s');
        }
    }
    say('bulk load', round($load / 1000).' s');
    foreach ($add['key'] as $key) {
        say('build index', round(timed(fn () => DB::statement("ALTER TABLE usage_events {$key}")) / 1000).' s  '.Str::before(Str::after($key, '`'), '`'));
    }
    DB::statement('ALTER TABLE usage_events '.implode(', ', $add['constraint']));
    abort_unless(DB::selectOne('SHOW CREATE TABLE usage_events')->{'Create Table'} === $definition
        || preg_replace('/ AUTO_INCREMENT=\d+/', '', DB::selectOne('SHOW CREATE TABLE usage_events')->{'Create Table'}) === preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition), 500, 'Schema was not restored.');

    say('build daily totals', round(timed(fn () => DB::statement('INSERT INTO daily_usage_aggregates (merchant_id, customer_id, billing_cycle_id, subscription_id, usage_date, total_units, event_count, aggregated_at)
        SELECT merchant_id, customer_id, billing_cycle_id, subscription_id, usage_date, SUM(units), COUNT(*), NOW(6) FROM usage_events
        GROUP BY merchant_id, customer_id, billing_cycle_id, subscription_id, usage_date')) / 1000).' s');
    DB::statement("INSERT INTO usage_meters (merchant_id, customer_id, billing_cycle_id, subscription_id, units)
        SELECT merchant_id, customer_id, billing_cycle_id, subscription_id, SUM(total_units) FROM daily_usage_aggregates WHERE billing_cycle_id > {$customers} GROUP BY 1, 2, 3, 4");
    DB::statement('ANALYZE TABLE usage_events, daily_usage_aggregates, billing_cycles, subscriptions, customers');
    DB::statement('DROP TABLE bench_numbers');
    exit;
}

if ($command === 'worker') {
    $times = $errors = [];
    $task = $option('task');
    $worker = (int) $option('worker');
    $begin = hrtime(true);
    if ($task === 'ingest') {
        $service = app(RecordUsage::class);
        $fixed = $option('customer');
        $pool = DB::table('customers')->where('merchant_id', '>', 1)->when($fixed, fn ($q) => $q->where('id', $fixed))
            ->inRandomOrder($worker + 1)->limit(5000)->get(['id', 'merchant_id'])->all();
        $begin = hrtime(true);
        $stop = $begin + (int) $option('seconds', 30) * 1e9;
        while (hrtime(true) < $stop) {
            $customer = $pool[array_rand($pool)];
            try {
                $times[] = timed(fn () => $service->record($customer->merchant_id, $customer->id, random_int(1, 20), Str::random(32),
                    CarbonImmutable::now('UTC')->subSeconds(random_int(1, 40000))));
            } catch (Throwable $exception) {
                $errors[] = Str::limit($exception->getMessage(), 160);
            }
        }
    } else {
        $rows = json_decode(file_get_contents($option('file')), true);
        foreach ($rows as $index => $row) {
            if ($index % (int) $option('of') !== $worker) {
                continue;
            }
            try {
                $times[] = timed(fn () => $task === 'aggregate'
                    ? (new AggregateUsageDay($row['merchant_id'], $row['customer_id'], $row['id'], '2026-12-15'))->handle()
                    : (new IssueInvoice($row['merchant_id'], $row['customer_id'], $row['id']))->handle(app(InvoiceCalculator::class)));
            } catch (Throwable $exception) {
                $errors[] = Str::limit($exception->getMessage(), 160);
            }
        }
    }
    echo json_encode(['times' => $times, 'errors' => $errors, 'seconds' => (hrtime(true) - $begin) / 1e9]);
    exit;
}

if ($command === 'measure') {
    $seconds = (int) $option('seconds', 30);
    foreach (DB::select("SELECT table_name AS name, data_length AS data, index_length AS indexes FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('usage_events', 'daily_usage_aggregates')") as $table) {
        say("size {$table->name}", ['rows' => DB::table($table->name)->count(), 'data_gb' => round($table->data / 2 ** 30, 2), 'index_gb' => round($table->indexes / 2 ** 30, 2)]);
    }
    $busiest = fn (string $operator) => DB::table('daily_usage_aggregates')->where('merchant_id', $operator, 1)->groupBy('customer_id')
        ->selectRaw('customer_id, SUM(event_count) AS events')->orderByDesc('events')->first();
    $hot = $busiest('>');
    $top = $busiest('=');
    say('busiest customers (events)', ['ingest test' => (int) $hot->events, 'overall' => (int) $top->events]);

    foreach ([1, 4, 8] as $processes) {
        say("ingest, {$processes} writers", rate(parallel($processes, ['--task=ingest', "--seconds={$seconds}"])));
    }
    say('ingest, 8 writers, 1 customer', rate(parallel(8, ['--task=ingest', "--seconds={$seconds}", "--customer={$hot->customer_id}"])));

    $owner = DB::table('customers')->find($hot->customer_id);
    DB::table('usage_meters')->where('customer_id', $owner->id)->update(['units' => null]);
    say('first event, uncounted cycle', round(timed(fn () => app(RecordUsage::class)->record($owner->merchant_id, $owner->id, 1, Str::random(32), CarbonImmutable::now('UTC')->subMinute())), 1).' ms');

    $file = tempnam(sys_get_temp_dir(), 'bench');
    $cycles = fn (string $status, int $limit) => DB::table('billing_cycles')->where('status', $status)->inRandomOrder(7)->limit($limit)->get(['id', 'merchant_id', 'customer_id']);
    $heavy = fn (string $status) => DB::table('billing_cycles')->where('status', $status)->orderBy('customer_id')->first(['id', 'merchant_id', 'customer_id']);
    foreach (['aggregate' => 'open', 'invoice' => 'closing'] as $task => $status) {
        $largest = $heavy($status);
        if ($largest === null) {
            say("{$task} jobs", 'skipped: no cycles left, seed again');

            continue;
        }
        file_put_contents($file, json_encode($cycles($status, 800)->reject(fn ($row) => $row->id === $largest->id)->values()));
        say("{$task} job, 4 workers", rate(parallel(4, ["--task={$task}", "--file={$file}"])));
        file_put_contents($file, json_encode([$largest]));
        $events = DB::table('daily_usage_aggregates')->where('billing_cycle_id', $largest->id)->when($task === 'aggregate', fn ($q) => $q->where('usage_date', '2026-12-15'))->sum('event_count');
        say("{$task} job, busiest customer", ['events' => (int) $events] + summary(parallel(1, ["--task={$task}", "--file={$file}"])['times']));
    }
    unlink($file);

    $customers = DB::table('customers')->where('merchant_id', 1)->count();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [round($query->time), Str::limit(preg_replace('/\s+/', ' ', $query->sql), 110)];
    });
    $build = fn () => app(Dashboard::class)->build(1, CarbonImmutable::now('UTC'));
    $first = timed($build);
    say('dashboard, large merchant', ['customers' => $customers, 'first_ms' => round($first), 'queries' => count($queries)]);
    rsort($queries);
    foreach (array_slice($queries, 0, 4) as [$time, $sql]) {
        say('  slowest query', "{$time} ms  {$sql}");
    }
    say('dashboard, repeated', summary(array_map(fn () => timed($build), range(1, 10))));
    say('dashboard, ordinary merchant', ['customers' => DB::table('customers')->where('merchant_id', 2)->count()]
        + summary(array_map(fn () => timed(fn () => app(Dashboard::class)->build(2, CarbonImmutable::now('UTC'))), range(1, 10))));

    $event = DB::table('usage_events')->where('merchant_id', 2)->first();
    foreach ([
        'explain retry lookup' => DB::table('usage_events')->where('merchant_id', 2)->where('idempotency_key', $event->idempotency_key),
        'explain daily total' => DB::table('usage_events')->where('merchant_id', 1)->where('customer_id', $top->customer_id)
            ->where('billing_cycle_id', DB::table('billing_cycles')->where('customer_id', $top->customer_id)->where('starts_at', '2026-12-01')->value('id'))->where('usage_date', '2026-12-15')->selectRaw('SUM(units)'),
    ] as $label => $query) {
        $plan = $query->explain()->first();
        say($label, ['key' => $plan->key, 'rows' => $plan->rows, 'extra' => $plan->Extra]);
    }
    exit;
}

if ($command === 'renew') {
    CarbonImmutable::setTestNow('2027-01-01 01:05:00 UTC');
    say('month-end dispatch', [
        'customers' => DB::table('customers')->count(), 'seconds' => round(timed(fn () => Artisan::call('billing:dispatch')) / 1000, 1),
        'new_cycles' => DB::table('billing_cycles')->where('starts_at', '2027-01-01')->count(), 'queued_invoices' => DB::table('jobs')->where('queue', 'billing')->count(),
    ]);
    exit;
}

fwrite(STDERR, "Commands: seed, measure, renew\n");
exit(1);
