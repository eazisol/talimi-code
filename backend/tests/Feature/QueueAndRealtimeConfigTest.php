<?php

namespace Tests\Feature;

use App\Jobs\ProcessLectureJob;
use Illuminate\Support\Str;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Guards the deployment-facing queue and Reverb settings (AUD-P1-005, AUD-P2-004).
 *
 * A queue connection whose retry_after is shorter than a job's $timeout hands a
 * still-running job to a second worker. For ProcessLectureJob that second copy
 * sees "Transcribing" and skips, burning an attempt and leaving the lecture stuck.
 */
class QueueAndRealtimeConfigTest extends TestCase
{
    /** Longest $timeout declared by any job in app/Jobs. */
    private function longestJobTimeout(): int
    {
        $longest = 0;

        foreach ((new Finder)->files()->in(app_path('Jobs'))->name('*.php') as $file) {
            $class = 'App\\Jobs\\'.Str::of($file->getRelativePathname())->beforeLast('.php')->replace('/', '\\');

            if (! class_exists($class)) {
                continue;
            }

            $timeout = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? null;
            $longest = max($longest, (int) $timeout);
        }

        return $longest;
    }

    public function test_process_lecture_job_is_the_longest_job_and_its_timeout_is_known(): void
    {
        $timeout = (new ReflectionClass(ProcessLectureJob::class))->getDefaultProperties()['timeout'];

        $this->assertSame(1800, $timeout);
        $this->assertSame($timeout, $this->longestJobTimeout());
    }

    public function test_every_queue_connection_retry_after_exceeds_the_longest_job_timeout(): void
    {
        $longest = $this->longestJobTimeout();
        $checked = [];

        foreach (config('queue.connections') as $name => $connection) {
            if (! array_key_exists('retry_after', $connection)) {
                continue; // sync/deferred/background/failover have none; SQS uses VisibilityTimeout.
            }

            $this->assertGreaterThan(
                $longest,
                (int) $connection['retry_after'],
                "queue.connections.{$name}.retry_after must exceed the longest job timeout ({$longest}s)."
            );
            $checked[] = $name;
        }

        foreach (['database', 'redis', 'beanstalkd'] as $expected) {
            $this->assertContains($expected, $checked);
        }
    }

    public function test_retry_after_defaults_are_safe_and_stay_env_overridable(): void
    {
        $keys = ['DB_QUEUE_RETRY_AFTER', 'REDIS_QUEUE_RETRY_AFTER', 'BEANSTALKD_QUEUE_RETRY_AFTER'];

        $defaults = $this->withEnv(array_fill_keys($keys, null), fn () => require config_path('queue.php'));
        $this->assertSame(2000, $defaults['connections']['database']['retry_after']);
        $this->assertSame(2000, $defaults['connections']['redis']['retry_after']);
        $this->assertSame(2000, $defaults['connections']['beanstalkd']['retry_after']);

        $overridden = $this->withEnv(array_fill_keys($keys, '3600'), fn () => require config_path('queue.php'));
        $this->assertSame(3600, $overridden['connections']['database']['retry_after']);
        $this->assertSame(3600, $overridden['connections']['redis']['retry_after']);
        $this->assertSame(3600, $overridden['connections']['beanstalkd']['retry_after']);
    }

    public function test_process_lecture_job_fails_on_timeout(): void
    {
        $defaults = (new ReflectionClass(ProcessLectureJob::class))->getDefaultProperties();

        $this->assertTrue($defaults['failOnTimeout']);
    }

    public function test_reverb_allowed_origins_default_to_any_origin(): void
    {
        $config = $this->withEnv(['REVERB_ALLOWED_ORIGINS' => null], fn () => require config_path('reverb.php'));

        $this->assertSame(['*'], $config['apps']['apps'][0]['allowed_origins']);
    }

    public function test_reverb_allowed_origins_are_read_from_the_environment(): void
    {
        $config = $this->withEnv(
            ['REVERB_ALLOWED_ORIGINS' => ' beta.talimi.co, talimi.co ,*.talimi.co,, '],
            fn () => require config_path('reverb.php'),
        );

        $this->assertSame(
            ['beta.talimi.co', 'talimi.co', '*.talimi.co'],
            $config['apps']['apps'][0]['allowed_origins'],
        );
    }

    public function test_a_blank_reverb_allowed_origins_value_does_not_lock_everyone_out(): void
    {
        $config = $this->withEnv(['REVERB_ALLOWED_ORIGINS' => ' , '], fn () => require config_path('reverb.php'));

        $this->assertSame(['*'], $config['apps']['apps'][0]['allowed_origins']);
    }

    /**
     * Evaluates a config file under temporary environment values, then restores them.
     *
     * @param  array<string, string|null>  $values  null unsets the variable
     */
    private function withEnv(array $values, callable $callback): mixed
    {
        $previous = [];

        foreach ($values as $key => $value) {
            $previous[$key] = [
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
            $this->setEnv($key, $value);
        }

        try {
            return $callback();
        } finally {
            foreach ($previous as $key => $state) {
                $this->setEnv($key, $state['env'] ?? $state['server'] ?? ($state['getenv'] === false ? null : $state['getenv']));
            }
        }
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            return;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
}
