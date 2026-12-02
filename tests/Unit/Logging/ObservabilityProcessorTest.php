<?php

namespace Tests\Unit\Logging;

use App\Logging\ObservabilityProcessor;
use Illuminate\Support\Facades\Context;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
use Tests\TestCase;

class ObservabilityProcessorTest extends TestCase
{
    public function test_it_adds_stable_fields_and_the_request_id(): void
    {
        Context::add('request_id', 'trace-123');

        $record = (new ObservabilityProcessor)(new LogRecord(
            new \DateTimeImmutable,
            'local',
            Level::Info,
            'hello',
        ));

        $this->assertSame('trace-123', $record->extra['request_id']);
        $this->assertArrayHasKey('service', $record->extra);
        $this->assertArrayHasKey('instance', $record->extra);
    }

    public function test_it_redacts_sensitive_keys_and_values_in_nested_data(): void
    {
        $processor = new ObservabilityProcessor;

        $record = $processor(new LogRecord(
            new \DateTimeImmutable,
            'local',
            Level::Error,
            'login failed',
            [
                'password' => 'super-secret',
                'payload' => ['api_key' => 'abc123', 'note' => 'token=abcdef123456'],
            ],
        ));

        $this->assertSame('[REDACTED]', $record->context['password']);
        $this->assertSame('[REDACTED]', $record->context['payload']['api_key']);
        $this->assertStringContainsString('[REDACTED]', $record->context['payload']['note']);
    }

    public function test_it_redacts_the_message_inside_a_throwable(): void
    {
        $processor = new ObservabilityProcessor;

        $record = $processor(new LogRecord(
            new \DateTimeImmutable,
            'local',
            Level::Error,
            'failed',
            ['exception' => new RuntimeException('Authorization: Bearer abcdef123456')],
        ));

        $this->assertStringContainsString('[REDACTED]', $record->context['exception']['message']);
        $this->assertStringNotContainsString('abcdef123456', $record->context['exception']['message']);
    }
}
