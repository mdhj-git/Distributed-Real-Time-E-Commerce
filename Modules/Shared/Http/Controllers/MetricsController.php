<?php

namespace Modules\Shared\Http\Controllers;

use Illuminate\Http\Response;
use Modules\Shared\Metrics\MetricsCollector;

class MetricsController
{
    public function __invoke(MetricsCollector $metrics): Response
    {
        return response($metrics->render(), 200, [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
