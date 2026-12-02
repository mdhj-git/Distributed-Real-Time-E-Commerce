'use strict';

const SENSITIVE = new Set([
  'password', 'password_confirmation', 'token', 'access_token', 'refresh_token',
  'authorization', 'api_key', 'apikey', 'secret', 'credentials', 'cookie',
]);

function redact(meta) {
  if (Array.isArray(meta)) return meta.map(redact);
  if (meta === null || typeof meta !== 'object') return meta;

  const out = {};
  for (const [key, value] of Object.entries(meta)) {
    const name = key.toLowerCase().replace(/[- ]/g, '_');
    out[key] = SENSITIVE.has(name) ? '[REDACTED]' : redact(value);
  }
  return out;
}

function log(level, message, meta = {}) {
  const entry = {
    timestamp: new Date().toISOString(),
    level,
    message,
    service: 'inventory',
    ...redact(meta),
  };
  console.log(JSON.stringify(entry));
}

module.exports = {
  info: (message, meta) => log('info', message, meta),
  warn: (message, meta) => log('warn', message, meta),
  error: (message, meta) => log('error', message, meta),
};
