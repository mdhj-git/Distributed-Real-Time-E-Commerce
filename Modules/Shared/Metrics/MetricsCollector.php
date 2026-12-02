<?php

namespace Modules\Shared\Metrics;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Requirement 6: a tiny Prometheus exposition backend.
 *
 * Counters live in Redis so every app replica writes to the SAME series and any
 * replica can render the whole picture. This keeps the dependency footprint at
 * zero (no new Composer package) and survives a replica restart.
 */
final class MetricsCollector
{
    public const PREFIX = 'r6:metrics:';

    /** @var list<float> */
    private const BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];

    public function recordRequest(string $instance, int $status, float $durationSeconds): void
    {
        $instance = self::label($instance);
        $class = self::statusClass($status);

        $this->incr('requests_total', 'instance="'.$instance.'",status="'.$class.'"');

        foreach (self::BUCKETS as $le) {
            if ($durationSeconds <= $le) {
                $this->incr('duration_bucket', "$instance|$le");
            }
        }

        // Microseconds as an integer: Redis HINCRBY is exact, floats are not.
        $this->incr('duration_sum', $instance, (int) round($durationSeconds * 1_000_000));
        $this->incr('duration_count', $instance);
        Redis::command('SADD', [self::PREFIX.'instances', $instance]);
    }

    /** @return list<string> */
    public function instances(): array
    {
        $values = Redis::command('SMEMBERS', [self::PREFIX.'instances']);

        return is_array($values) ? array_values(array_map('strval', $values)) : [];
    }

    public function render(): string
    {
        $instances = $this->instances();
        $lines = [
            '# HELP http_requests_total Total HTTP requests served by the app replicas.',
            '# TYPE http_requests_total counter',
        ];

        foreach ($this->hash('requests_total') as $field => $value) {
            $lines[] = 'http_requests_total{'.$field.'} '.$value;
        }

        $lines[] = '# HELP http_request_duration_seconds Request latency in seconds.';
        $lines[] = '# TYPE http_request_duration_seconds histogram';

        foreach ($instances as $instance) {
            foreach (self::BUCKETS as $le) {
                $value = $this->hashField('duration_bucket', "$instance|".self::le($le));
                $lines[] = 'http_request_duration_seconds_bucket{instance="'.$instance.'",le="'.self::le($le).'"} '.$value;
            }

            $lines[] = 'http_request_duration_seconds_bucket{instance="'.$instance.'",le="+Inf"} '.$this->hashField('duration_count', $instance);
            $lines[] = 'http_request_duration_seconds_sum{instance="'.$instance.'"} '.round($this->hashField('duration_sum', $instance) / 1_000_000, 6);
            $lines[] = 'http_request_duration_seconds_count{instance="'.$instance.'"} '.$this->hashField('duration_count', $instance);
        }

        foreach ($this->queueMetrics() as $name => $value) {
            $lines[] = '# HELP '.$name.' RabbitMQ orders queue state.';
            $lines[] = '# TYPE '.$name.' gauge';
            $lines[] = $name.'{queue="orders"} '.$value;
        }

        $lines[] = '# HELP queue_workers_active Workers with a fresh Redis heartbeat.';
        $lines[] = '# TYPE queue_workers_active gauge';
        $lines[] = 'queue_workers_active '.$this->activeWorkers();

        return implode("\n", $lines)."\n";
    }

    private function statusClass(int $status): string
    {
        return match (true) {
            $status >= 500 => '5xx',
            $status >= 400 => '4xx',
            $status >= 300 => '3xx',
            default => '2xx',
        };
    }

    private function incr(string $key, string $field, int $by = 1): void
    {
        Redis::command('HINCRBY', [self::PREFIX.$key, $field, $by]);
    }

    /** @return array<string, int> */
    private function hash(string $key): array
    {
        $out = [];
        foreach ($this->pairs(Redis::command('HGETALL', [self::PREFIX.$key])) as $field => $value) {
            $out[$field] = (int) $value;
        }

        ksort($out);

        return $out;
    }

    private function hashField(string $key, string $field): int
    {
        $value = Redis::command('HGET', [self::PREFIX.$key, $field]);

        return is_numeric($value) ? (int) $value : 0;
    }

    /** @return array<string, int> */
    private function queueMetrics(): array
    {
        $connection = config('queue.connections.rabbitmq.hosts.0');

        if (! is_array($connection)) {
            return [];
        }

        try {
            $url = 'http://'.$connection['host'].':15672/api/queues/%2F/orders';
            $response = Http::timeout(2)
                ->withBasicAuth((string) $connection['user'], (string) $connection['password'])
                ->get($url);

            if (! $response->successful()) {
                return [];
            }

            return [
                'rabbitmq_queue_messages_ready' => (int) $response->json('messages_ready', 0),
                'rabbitmq_queue_messages_unacknowledged' => (int) $response->json('messages_unacknowledged', 0),
            ];
        } catch (Throwable) {
            // Monitoring must never break the endpoint it measures.
            return [];
        }
    }

    private function activeWorkers(): int
    {
        $seen = Redis::command('HGETALL', [self::PREFIX.'workers']);
        $active = 0;
        $now = time();

        foreach ($this->pairs($seen) as $timestamp) {
            if (is_numeric($timestamp) && $now - (int) $timestamp <= 30) {
                $active++;
            }
        }

        return $active;
    }

    /**
     * @param  mixed  $values
     * @return array<string, string>
     */
    private function pairs(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        if (array_is_list($values)) {
            $out = [];
            for ($i = 0; $i + 1 < count($values); $i += 2) {
                $out[(string) $values[$i]] = (string) $values[$i + 1];
            }

            return $out;
        }

        $out = [];
        foreach ($values as $field => $value) {
            $out[(string) $field] = (string) $value;
        }

        return $out;
    }

    private static function label(string $value): string
    {
        return preg_replace('/[^A-Za-z0-9_.-]/', '_', $value) ?? 'unknown';
    }

    private static function le(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
