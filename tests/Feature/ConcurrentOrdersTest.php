<?php

namespace Tests\Feature;

use App\Exceptions\KitchenFullException;
use App\Models\Order;
use App\Services\KitchenService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Throwable;

/**
 * Proves the capacity check is race-free: many processes try to place an
 * order at the same instant against a shared (file) SQLite database, and
 * exactly `capacity` of them must be accepted.
 */
#[Group('concurrency')]
class ConcurrentOrdersTest extends TestCase
{
    private const CAPACITY = 5;

    private const WORKERS = 20;

    private string $dbPath;

    private string $resultsDir;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl extension is required for the concurrency test.');
        }

        $this->dbPath = tempnam(sys_get_temp_dir(), 'kitchen-db-');
        $this->resultsDir = sys_get_temp_dir().'/kitchen-results-'.getmypid();
        @mkdir($this->resultsDir);

        config(['database.connections.sqlite.database' => $this->dbPath]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        array_map('unlink', glob($this->resultsDir.'/*') ?: []);
        @rmdir($this->resultsDir);
        foreach ([$this->dbPath, $this->dbPath.'-wal', $this->dbPath.'-shm'] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_only_capacity_orders_are_accepted_under_concurrent_load(): void
    {
        DB::disconnect('sqlite'); // children must not share the parent's connection
        $startAt = microtime(true) + 0.5;
        $pids = [];

        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'fork failed');

            if ($pid === 0) {
                $this->runWorker($i, $startAt); // never returns
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = array_map('file_get_contents', glob($this->resultsDir.'/*'));
        $counts = array_count_values($results);

        $this->assertCount(self::WORKERS, $results, 'every worker must report a result');
        $this->assertSame(self::CAPACITY, $counts['accepted'] ?? 0, 'accepted orders: '.json_encode($counts));
        $this->assertSame(self::WORKERS - self::CAPACITY, $counts['rejected'] ?? 0, 'rejected orders: '.json_encode($counts));
        $this->assertSame(self::CAPACITY, Order::active()->count());
    }

    private function runWorker(int $i, float $startAt): never
    {
        $result = 'error';

        try {
            DB::purge('sqlite');
            $kitchen = new KitchenService(self::CAPACITY, 60, autoComplete: false);

            while (microtime(true) < $startAt) {
                usleep(100);
            }

            $kitchen->placeOrder(['burger'], CarbonImmutable::now()->addHour());
            $result = 'accepted';
        } catch (KitchenFullException) {
            $result = 'rejected';
        } catch (Throwable $e) {
            $result = 'error: '.$e->getMessage();
        }

        file_put_contents("{$this->resultsDir}/{$i}", $result);

        // Exit immediately without running PHPUnit's shutdown handlers in the child.
        posix_kill(getmypid(), SIGKILL);
        exit(0);
    }
}
