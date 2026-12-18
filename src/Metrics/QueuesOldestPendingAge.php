<?php

namespace RenokiCo\HorizonExporter\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\JobPayload;
use RenokiCo\HorizonExporter\Measurements;
use RenokiCo\LaravelExporter\GaugeMetric;

/**
 * How long the job at the head of each measured queue's pending list has waited.
 *
 * A job keeps the pushedAt of its first push when it is delayed or released and later goes back onto
 * the list, so its wait is read from Horizon's job record instead: Horizon sets the record's
 * updated_at when the job is pushed, released and moved back onto the list. pushedAt is the
 * fallback for a job whose record was trimmed. A delayed job counts from when a worker moved it
 * back onto the list, which may be later than the time it became due.
 *
 * One scrape is two Redis pipelines per PER_PIPELINE queues: LINDEX on each queue, then HMGET on
 * the record of each head job.
 */
class QueuesOldestPendingAge extends GaugeMetric
{
    /**
     * The group this metric gets shown into.
     *
     * @var string|null
     */
    public static $showsOnGroup = 'horizon-metrics';

    /**
     * Perform the update call on the collector.
     *
     * @return void
     */
    public function update(): void
    {
        $queue = app('queue')->connection(config('horizon-exporter.queue_connection'));

        // Only a Redis queue has pending lists to read; any other connection has no age to report.
        if (! $queue instanceof RedisQueue) {
            return;
        }

        $now = (float) CarbonImmutable::now()->format('U.u');

        foreach (array_chunk(app(MetricsRepository::class)->measuredQueues(), Measurements::PER_PIPELINE) as $names) {
            $heads = $queue->getConnection()->pipeline(function ($pipe) use ($names, $queue) {
                foreach ($names as $name) {
                    $pipe->lindex($queue->getQueue($name), 0);
                }
            });

            $heads = collect($names)
                ->combine($heads)
                ->filter(fn ($head) => is_string($head))
                ->map(fn (string $head) => new JobPayload($head));

            $records = $heads->isEmpty() ? [] : array_combine($heads->keys()->all(), Redis::connection('horizon')->pipeline(function ($pipe) use ($heads) {
                foreach ($heads as $head) {
                    $pipe->hmget($head->id(), ['status', 'updated_at']);
                }
            }));

            foreach ($names as $name) {
                $this->set(
                    value: isset($heads[$name]) ? max(0, $now - $this->waitingSince($heads[$name], $records[$name], $now)) : 0,
                    labels: ['queue' => $name],
                );
            }
        }
    }

    /**
     * When the job went onto the pending list: its pending record's updated_at, else its pushedAt.
     *
     * @param  \Laravel\Horizon\JobPayload  $head
     * @param  mixed  $record  The HMGET reply of status and updated_at.
     * @param  float  $now
     * @return float
     */
    protected function waitingSince(JobPayload $head, $record, float $now): float
    {
        [$status, $updatedAt] = array_values((array) $record);

        if ($status === 'pending' && is_numeric($updatedAt)) {
            return (float) $updatedAt;
        }

        // A payload pushed around Horizon has no pushedAt: no push time is known, so it reads as no wait.
        return (float) ($head->decoded['pushedAt'] ?? $now);
    }

    /**
     * Get the metric name.
     *
     * @return string
     */
    protected function name(): string
    {
        return 'horizon_queue_oldest_pending_age_seconds';
    }

    /**
     * Get the metric help.
     *
     * @return string
     */
    protected function help(): string
    {
        return 'Get the seconds the oldest pending job has waited, by queue (0 when the queue is empty).';
    }

    /**
     * Get the metric allowed labels.
     *
     * @return array
     */
    protected function allowedLabels(): array
    {
        return ['queue'];
    }
}
