'use strict';

// Requirement 6: dependency-free Prometheus exposition for the gRPC inventory service.
// Counters are local to this single service; Prometheus scrapes it directly.

const http = require('http');

const BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];

const calls = new Map();
const histogramBuckets = new Map();
const durationSums = new Map();
const durationCounts = new Map();

function bump(map, key, by = 1) {
  map.set(key, (map.get(key) || 0) + by);
}

function le(value) {
  return String(value);
}

function record(method, status, durationSeconds) {
  const name = String(method).replace(/[^A-Za-z0-9_]/g, '_');
  const outcome = status === 0 ? 'OK' : 'ERROR';
  bump(calls, `${name}|${outcome}`);
  bump(durationCounts, name);
  bump(durationSums, name, durationSeconds);

  for (const bucket of BUCKETS) {
    if (durationSeconds <= bucket) bump(histogramBuckets, `${name}|${le(bucket)}`);
  }
}

function render() {
  const lines = [
    '# HELP inventory_grpc_calls_total gRPC calls handled by the inventory service.',
    '# TYPE inventory_grpc_calls_total counter',
  ];

  for (const [key, value] of [...calls.entries()].sort()) {
    const [method, outcome] = key.split('|');
    lines.push(`inventory_grpc_calls_total{method="${method}",outcome="${outcome}"} ${value}`);
  }

  lines.push('# HELP inventory_grpc_duration_seconds gRPC handler latency in seconds.');
  lines.push('# TYPE inventory_grpc_duration_seconds histogram');

  for (const name of [...durationCounts.keys()].sort()) {
    for (const bucket of BUCKETS) {
      lines.push(
        `inventory_grpc_duration_seconds_bucket{method="${name}",le="${le(bucket)}"} ` +
        (histogramBuckets.get(`${name}|${le(bucket)}`) || 0),
      );
    }
    lines.push(`inventory_grpc_duration_seconds_bucket{method="${name}",le="+Inf"} ${durationCounts.get(name)}`);
    lines.push(`inventory_grpc_duration_seconds_sum{method="${name}"} ${(durationSums.get(name) || 0).toFixed(6)}`);
    lines.push(`inventory_grpc_duration_seconds_count{method="${name}"} ${durationCounts.get(name)}`);
  }

  return lines.join('\n') + '\n';
}

function start(port) {
  const server = http.createServer((req, res) => {
    if (req.url && req.url.split('?')[0] === '/metrics') {
      res.writeHead(200, { 'Content-Type': 'text/plain; version=0.0.4; charset=utf-8' });
      res.end(render());
      return;
    }
    res.writeHead(404, { 'Content-Type': 'text/plain' });
    res.end('not found\n');
  });

  server.listen(Number(port), '0.0.0.0');
  return server;
}

module.exports = { record, render, start };
