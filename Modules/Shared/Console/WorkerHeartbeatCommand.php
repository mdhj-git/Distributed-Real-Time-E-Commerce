<?php

namespace Modules\Shared\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Redis;
use Modules\Shared\Metrics\MetricsCollector;

/**
 * Requirement 6: the RabbitMQ driver polls with basic_get, so RabbitMQ reports
 * zero "consumers" even while workers are healthy. A Redis heartbeat gives the
 * monitoring stack a truthful liveness signal for each worker container.
 */
class WorkerHeartbeatCommand extends Command
{
    protected $signature = 'r6:worker-heartbeat {--interval=10}';

    protected $description = 'Publish a liveness heartbeat so monitoring can detect stopped workers.';

    public function handle(): int
    {
        $instance = (string) (env('METRICS_INSTANCE') ?: gethostname());
        $interval = max(1, (int) $this->option('interval'));

        while (true) {
            Redis::command('HSET', [MetricsCollector::PREFIX.'workers', $instance, (string) time()]);
            sleep($interval);
        }
    }
}
