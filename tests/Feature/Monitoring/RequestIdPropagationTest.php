<?php

namespace Tests\Feature\Monitoring;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Modules\Notifications\Jobs\SendOrderEmailJob;
use Modules\Orders\Contracts\Events\OrderPlaced;
use Modules\Orders\Contracts\Events\OrderStatusChanged;
use Tests\TestCase;

class RequestIdPropagationTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_placed_email_job_carries_the_request_id(): void
    {
        Queue::fake();
        Context::add('request_id', 'trace-order-1');

        OrderPlaced::dispatch(orderId: 9, userId: 4);

        Queue::assertPushed(SendOrderEmailJob::class, function (SendOrderEmailJob $job): bool {
            return $job->requestId === 'trace-order-1';
        });
    }

    public function test_order_status_email_job_carries_the_request_id(): void
    {
        Queue::fake();
        Context::add('request_id', 'trace-status-1');

        OrderStatusChanged::dispatch(orderId: 9, userId: 4, from: 'pending', to: 'confirmed');

        Queue::assertPushed(SendOrderEmailJob::class, function (SendOrderEmailJob $job): bool {
            return $job->requestId === 'trace-status-1';
        });
    }
}
