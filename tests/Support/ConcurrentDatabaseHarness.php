<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Runs a callback in independent PHP processes against the same test database.
 *
 * The filesystem barrier deliberately waits for every worker to establish its
 * own MySQL connection before releasing the workload.  This avoids mistaking
 * sequential test calls for contention.
 */
final class ConcurrentDatabaseHarness
{
    /**
     * @param  Closure(int): string  $attempt
     * @return array{results: array<int, array<string, mixed>>, metrics: array<string, int|float>}
     */
    public static function run(int $attempts, Closure $attempt, ?int $maximumWorkers = null): array
    {
        if (! function_exists('pcntl_fork')) {
            throw new RuntimeException('The pcntl extension is required for database concurrency tests.');
        }

        if ($attempts < 1) {
            throw new RuntimeException('At least one concurrent attempt is required.');
        }

        $maximumWorkers ??= min($attempts, max(2, (int) env('FINACOURT_CONCURRENCY_WORKERS', 20)));
        $maximumWorkers = max(1, min($attempts, $maximumWorkers));
        $allResults = [];

        foreach (array_chunk(range(1, $attempts), $maximumWorkers) as $batch) {
            $allResults = [...$allResults, ...self::runBatch($batch, $attempt)];
        }

        return [
            'results' => $allResults,
            'metrics' => self::metrics($allResults, $maximumWorkers),
        ];
    }

    /**
     * @param  array<int, int>  $attempts
     * @param  Closure(int): string  $attempt
     * @return array<int, array<string, mixed>>
     */
    private static function runBatch(array $attempts, Closure $attempt): array
    {
        $directory = sys_get_temp_dir().'/finacourt-booking-race-'.Str::uuid();
        if (! mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create concurrency barrier directory [{$directory}].");
        }

        $processes = [];

        try {
            // Do not allow a PDO connection inherited by forked children to be
            // reused. Every child purges and reconnects before declaring ready.
            DB::disconnect();

            foreach ($attempts as $number) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork a concurrency test worker.');
                }

                if ($pid === 0) {
                    self::runWorker($directory, $number, $attempt);
                }

                $processes[$number] = $pid;
            }

            self::waitFor(
                fn (): bool => count(glob("{$directory}/ready-*.json") ?: []) === count($attempts),
                'Workers did not establish independent database connections in time.',
            );

            touch("{$directory}/start");

            foreach ($processes as $number => $pid) {
                pcntl_waitpid($pid, $status);
                if (! self::workerTerminatedNormally($status)) {
                    throw new RuntimeException("Concurrency worker {$number} exited unexpectedly.");
                }
            }

            $results = [];
            foreach ($attempts as $number) {
                $path = "{$directory}/result-{$number}.json";
                if (! is_file($path)) {
                    throw new RuntimeException("Concurrency worker {$number} did not write a result.");
                }

                /** @var array<string, mixed> $result */
                $result = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
                $results[] = $result;
            }

            return $results;
        } finally {
            foreach ($processes as $pid) {
                $waited = pcntl_waitpid($pid, $status, WNOHANG);
                if ($waited === 0 && function_exists('posix_kill')) {
                    posix_kill($pid, SIGTERM);
                    pcntl_waitpid($pid, $status);
                }
            }

            DB::purge();
            self::deleteDirectory($directory);
        }
    }

    /** @param Closure(int): string $attempt */
    private static function runWorker(string $directory, int $number, Closure $attempt): never
    {
        try {
            DB::purge();
            $connection = DB::connection();
            $connectionId = (int) $connection->selectOne('select connection_id() as id')->id;
            file_put_contents("{$directory}/ready-{$number}.json", json_encode([
                'attempt' => $number,
                'connection_id' => $connectionId,
            ], JSON_THROW_ON_ERROR));

            self::waitFor(
                fn (): bool => is_file("{$directory}/start"),
                'The parent did not release the concurrency barrier in time.',
            );

            $started = hrtime(true);
            $outcome = $attempt($number);
            $durationMs = (hrtime(true) - $started) / 1_000_000;
            file_put_contents("{$directory}/result-{$number}.json", json_encode([
                'attempt' => $number,
                'outcome' => $outcome,
                'connection_id' => $connectionId,
                'duration_ms' => round($durationMs, 3),
            ], JSON_THROW_ON_ERROR));
            // PHPUnit test cases register database-migration teardown callbacks.
            // A normal PHP exit from a forked child can run those inherited
            // callbacks and rollback the shared test schema. SIGKILL is used
            // only after the result has been synchronously written; the OS
            // closes the child's independent PDO connection without callbacks.
            self::terminateWorker();
        } catch (\Throwable $exception) {
            file_put_contents("{$directory}/result-{$number}.json", json_encode([
                'attempt' => $number,
                'outcome' => 'error',
                'connection_id' => isset($connectionId) ? $connectionId : null,
                'duration_ms' => isset($started) ? round((hrtime(true) - $started) / 1_000_000, 3) : 0,
                'error' => $exception::class.': '.$exception->getMessage(),
            ], JSON_THROW_ON_ERROR));
            self::terminateWorker();
        }
    }

    /** @param array<int, array<string, mixed>> $results
     * @return array<string, int|float>
     */
    private static function metrics(array $results, int $maximumWorkers): array
    {
        $durations = array_map(fn (array $result): float => (float) $result['duration_ms'], $results);
        sort($durations);
        $count = count($results);
        $outcomes = array_count_values(array_map(fn (array $result): string => (string) $result['outcome'], $results));
        $p95Index = max(0, (int) ceil($count * 0.95) - 1);

        return [
            'attempts' => $count,
            'peak_concurrency' => $count === 0 ? 0 : min($count, $maximumWorkers),
            'created' => $outcomes['created'] ?? 0,
            'rejected' => $outcomes['rejected'] ?? 0,
            'errors' => $outcomes['error'] ?? 0,
            'average_ms' => $count === 0 ? 0 : round(array_sum($durations) / $count, 3),
            'p95_ms' => $durations[$p95Index] ?? 0,
            'max_ms' => $durations === [] ? 0 : max($durations),
        ];
    }

    /** @param Closure(): bool $condition */
    private static function waitFor(Closure $condition, string $message, int $timeoutMilliseconds = 15_000): void
    {
        $deadline = hrtime(true) + ($timeoutMilliseconds * 1_000_000);
        while (! $condition()) {
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException($message);
            }

            usleep(1_000);
        }
    }

    private static function deleteDirectory(string $directory): void
    {
        foreach (glob("{$directory}/*") ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($directory);
    }

    /** @param array<string, int|float> $metrics */
    public static function recordMetrics(string $scenario, array $metrics): void
    {
        $path = env('FINACOURT_CONCURRENCY_METRICS_FILE');
        if (! is_string($path) || $path === '') {
            return;
        }

        file_put_contents($path, json_encode([
            'scenario' => $scenario,
            'metrics' => $metrics,
            'recorded_at' => now('UTC')->toIso8601String(),
        ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private static function terminateWorker(): never
    {
        if (! function_exists('posix_kill')) {
            throw new RuntimeException('The posix extension is required to safely terminate forked test workers.');
        }

        posix_kill(posix_getpid(), SIGKILL);

        throw new RuntimeException('Unable to terminate forked worker.');
    }

    private static function workerTerminatedNormally(int $status): bool
    {
        return (pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)
            || (pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL);
    }
}
