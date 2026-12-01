<?php

use Modules\Shared\Http\Controllers\MetricsController;

// Intentionally minimal. The pages of the web UI are served by Modules/Web, without the "web" middleware group
// (no session, no CSRF). Prometheus scrapes this plain text endpoint; it must never be throttled or authenticated.

Route::get('/metrics', MetricsController::class)->name('metrics');
