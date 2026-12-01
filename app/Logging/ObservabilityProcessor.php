<?php

namespace App\Logging;

use Illuminate\Support\Facades\Context;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Requirement 6: every log line is a stable JSON object with the same fields,
 * carries the request id, and never leaks credentials.
 */
final class ObservabilityProcessor implements ProcessorInterface
{
    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'token', 'access_token', 'refresh_token',
        'authorization', 'api_key', 'apikey', 'secret', 'credentials', 'cookie',
    ];

    /** @var list<string> */
    private const SECRET_ENV = [
        'APP_KEY', 'JWT_SECRET', 'DB_PASSWORD', 'MAIL_PASSWORD', 'MAIL_USERNAME',
        'MAIL_FROM_ADDRESS', 'RABBITMQ_PASSWORD', 'REDIS_PASSWORD',
        'INVENTORY_DB_PASS', 'INVENTORY_DB_ROOT_PASS',
    ];

    public function __invoke(LogRecord $record): LogRecord
    {
        $requestId = Context::get('request_id');
        $extra = $record->extra;

        $extra['service'] = (string) (env('SERVICE_NAME') ?: 'app');
        $extra['instance'] = (string) (env('METRICS_INSTANCE') ?: gethostname());
        $extra['request_id'] = is_string($requestId) && $requestId !== '' ? $requestId : null;

        return $record->with(
            message: $this->scrub($record->message),
            context: $this->redact($record->context),
            extra: $this->redact($extra),
        );
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    private function redact(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->scrub($value);
        }

        // Laravel puts the raw Throwable in context; scrub its message too.
        if ($value instanceof \Throwable) {
            return [
                'class' => get_class($value),
                'message' => $this->scrub($value->getMessage()),
                'code' => $value->getCode(),
                'file' => $this->scrub($value->getFile()),
                'line' => $value->getLine(),
            ];
        }

        if (is_object($value)) {
            $clone = clone $value;
            foreach (get_object_vars($clone) as $property => $item) {
                $clone->{$property} = $this->redact($item);
            }

            return $clone;
        }

        if (! is_array($value)) {
            return $value;
        }

        $out = [];

        foreach ($value as $key => $item) {
            $name = is_string($key) ? strtolower(str_replace(['-', ' '], '_', $key)) : '';

            if (in_array($name, self::SENSITIVE_KEYS, true)) {
                $out[$key] = '[REDACTED]';

                continue;
            }

            $out[$key] = $this->redact($item);
        }

        return $out;
    }

    private function scrub(string $value): string
    {
        $value = str_replace($this->secrets(), '[REDACTED]', $value);

        $value = preg_replace(
            '/\b(authorization\s*[:=]\s*bearer\s+)[\'"\s]*[A-Za-z0-9._~+\/=-]{6,}/i',
            '$1[REDACTED]',
            $value,
        ) ?? $value;

        $value = preg_replace(
            '/\b(bearer\s+|authorization\s*[:=]\s*)[\'"\s]*[A-Za-z0-9._~+\/=-]{6,}/i',
            '$1[REDACTED]',
            $value,
        ) ?? $value;

        return preg_replace(
            '/\b(password|token|secret)\s*[:=]\s*[\'"\s]*[A-Za-z0-9._~+\/=-]{4,}/i',
            '$1=[REDACTED]',
            $value,
        ) ?? $value;
    }

    /** @return list<string> */
    private function secrets(): array
    {
        $secrets = [];

        foreach (self::SECRET_ENV as $name) {
            $value = env($name);
            if (is_string($value) && strlen($value) >= 4) {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }
}
