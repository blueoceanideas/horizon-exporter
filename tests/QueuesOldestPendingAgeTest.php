<?php

namespace RenokiCo\HorizonExporter\Test;

use Carbon\CarbonImmutable;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\JobPayload;
use RenokiCo\HorizonExporter\Measurements;
use RenokiCo\LaravelExporter\Exporter;

class QueuesOldestPendingAgeTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_an_empty_queue_reports_zero()
    {
        Queue::push(new Jobs\BasicJob);
        $this->work();

        $this->assertSame(0.0, $this->ageOf('default'));
    }

    public function test_a_backlog_reports_the_wait_of_the_job_at_the_head()
    {
        Queue::push(new Jobs\BasicJob);
        $this->work();

        Queue::push(new Jobs\BasicJob);
        Queue::push(new Jobs\BasicJob2);

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(120));
        $age = $this->ageOf('default');

        $this->assertGreaterThanOrEqual(120.0, $age);
        $this->assertLessThan(125.0, $age);

        // The head is the oldest job: once it is worked, the next one is at the head.
        $this->work();
        $this->assertStringContainsString('BasicJob2', (string) $this->queue()->getConnection()->lindex('queues:default', 0));
    }

    public function test_every_measured_queue_is_reported()
    {
        Redis::connection('horizon')->sadd('measured_queues', 'queue:default', 'queue:other', 'queue:empty');

        Queue::pushOn('other', new Jobs\BasicJob);

        $response = Exporter::exportAsPlainText('horizon-metrics');

        $this->assertSame(3, substr_count($response, 'horizon_queue_oldest_pending_age_seconds{queue='));
        $this->assertSame(0.0, $this->ageOf('empty'));
        $this->assertGreaterThanOrEqual(0.0, $this->ageOf('other'));
    }

    /**
     * A delayed or released job keeps the pushedAt of its first push when it goes back onto the
     * queue, so its wait is measured from Horizon's record of when it went back, not from pushedAt.
     */
    public function test_a_delayed_or_released_job_is_measured_from_when_it_went_back_onto_the_queue()
    {
        Queue::push(new Jobs\BasicJob);
        $this->work();

        Queue::push(new Jobs\ReleasedJob);
        $this->work(); // Released with a 1 second delay.
        Queue::later(1, new Jobs\BasicJob2);

        $pushedAt = collect(Redis::connection('default')->zrange('queues:default:delayed', 0, -1))
            ->map(fn ($payload) => (new JobPayload($payload))->decoded['pushedAt'])
            ->all();

        usleep(1_500_000);

        $this->queue()->migrateExpiredJobs('queues:default:delayed', 'queues:default');

        $heads = collect($this->queue()->getConnection()->lrange('queues:default', 0, -1))
            ->map(fn ($payload) => new JobPayload($payload));

        $this->assertCount(2, $heads);
        // Both kept their first pushedAt, 1.5 seconds or more ago.
        $this->assertEqualsCanonicalizing($pushedAt, $heads->map(fn ($payload) => $payload->decoded['pushedAt'])->all());
        $this->assertGreaterThan(1.5, microtime(true) - (float) $heads->first()->decoded['pushedAt']);

        // Measured from when they went back: well under the 1.5 seconds they waited delayed.
        $this->assertLessThan(1.0, $this->ageOf('default'));
    }

    public function test_a_job_without_a_horizon_record_falls_back_to_pushed_at()
    {
        Queue::push(new Jobs\BasicJob);
        $this->work();

        Queue::push(new Jobs\BasicJob);

        $head = new JobPayload($this->queue()->getConnection()->lindex('queues:default', 0));
        Redis::connection('horizon')->del($head->id());

        CarbonImmutable::setTestNow(CarbonImmutable::now()->addSeconds(300));
        $age = $this->ageOf('default');

        $this->assertGreaterThanOrEqual(300.0, $age);
        $this->assertLessThan(305.0, $age);
    }

    public function test_redis_round_trips_do_not_grow_with_the_queues()
    {
        $roundTrips = function (int $queues) {
            Redis::flushall();
            $this->app->forgetScopedInstances(); // A new scrape is a new request.

            foreach (range(1, $queues) as $i) {
                Redis::connection('horizon')->sadd('measured_queues', "queue:q{$i}");
                Queue::pushOn("q{$i}", new Jobs\BasicJob);
            }

            $calls = 0;
            foreach (['default', 'horizon'] as $connection) {
                Redis::connection($connection)->setEventDispatcher($this->app['events']);
            }
            Event::listen(CommandExecuted::class, function () use (&$calls) {
                $calls++;
            });

            Exporter::exportAsPlainText('horizon-metrics');

            Event::forget(CommandExecuted::class);

            return $calls;
        };

        $few = $roundTrips(3);
        $many = $roundTrips(Measurements::PER_PIPELINE - 1);

        $this->assertSame($few, $many);
    }

    /**
     * The gauge's value for a queue, from a scrape.
     */
    protected function ageOf(string $queue): float
    {
        $response = Exporter::exportAsPlainText('horizon-metrics');

        $this->assertMatchesRegularExpression(
            '/^laravel_horizon_queue_oldest_pending_age_seconds\{queue="'.preg_quote($queue, '/').'"\} (\S+)$/m',
            $response,
        );

        preg_match('/^laravel_horizon_queue_oldest_pending_age_seconds\{queue="'.preg_quote($queue, '/').'"\} (\S+)$/m', $response, $matches);

        return (float) $matches[1];
    }

    /**
     * @return \Laravel\Horizon\RedisQueue
     */
    protected function queue()
    {
        return app('queue')->connection('redis');
    }
}
