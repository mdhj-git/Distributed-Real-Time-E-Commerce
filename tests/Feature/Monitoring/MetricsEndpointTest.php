<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Modules\Shared\Metrics\MetricsCollector;
use Tests\TestCase;

class MetricsEndpointTest extends TestCase
{
    public function test_metrics_endpoint_exposes_prometheus_text_with_all_families(): void
    {
        Http::fake([
            '*/api/queues/%2F/orders' => Http::response([
                'messages_ready' => 4,
                'messages_unacknowledged' => 2,
            ]),
        ]);

        Redis::shouldReceive('command')->andReturnUsing(function (string $command, array $params): mixed {
            $key = $params[0] ?? '';

            return match (true) {
                $command === 'HGETALL' && $key === MetricsCollector::PREFIX.'requests_total' => [
                    'instance="app-1",status="2xx"' => 3,
                    'instance="app-1",status="5xx"' => 1,
                ],
                $command === 'SMEMBERS' && $key === MetricsCollector::PREFIX.'instances' => ['app-1'],
                $command === 'HGETALL' && $key === MetricsCollector::PREFIX.'workers' => ['worker-1' => time()],
                $command === 'HGET' && str_starts_with($key, MetricsCollector::PREFIX.'duration_') => 1,
                default => null,
            };
        });

        $response = $this->get('/metrics');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');

        $body = $response->getContent();
        $this->assertStringContainsString('# TYPE http_requests_total counter', $body);
        $this->assertStringContainsString('http_requests_total{instance="app-1",status="2xx"} 3', $body);
        $this->assertStringContainsString('# TYPE http_request_duration_seconds histogram', $body);
        $this->assertStringContainsString('http_request_duration_seconds_bucket{instance="app-1",le="+Inf"} 1', $body);
        $this->assertStringContainsString('rabbitmq_queue_messages_ready{queue="orders"} 4', $body);
        $this->assertStringContainsString('queue_workers_active 1', $body);
    }

    public function test_metrics_requests_are_not_double_counted_by_the_scrape_itself(): void
    {
        $recorded = false;

        Redis::shouldReceive('command')->andReturnUsing(function (string $command) use (&$recorded): mixed {
            if ($command === 'HINCRBY') {
                $recorded = true;
            }

            return null;
        });

        Http::fake();

        $this->get('/metrics')->assertOk();

        $this->assertFalse($recorded, 'A scrape must not record another scrape.');
    }
}
