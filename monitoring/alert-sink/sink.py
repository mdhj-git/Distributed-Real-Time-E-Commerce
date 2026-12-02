#!/usr/bin/env python3
"""Requirement 6: a local Alertmanager webhook receiver for the demo.

Every alert is printed as one JSON line to stdout, so `docker compose logs alert-sink`
is the proof that an alert fired without needing an external notification service.
"""
import json
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


class Handler(BaseHTTPRequestHandler):
    def do_POST(self):
        length = int(self.headers.get("Content-Length", 0))
        body = self.rfile.read(length).decode("utf-8", "replace")
        try:
            payload = json.loads(body)
        except json.JSONDecodeError:
            payload = {"raw": body}

        for alert in payload.get("alerts", []):
            line = {
                "timestamp": datetime.now(timezone.utc).isoformat(),
                "status": alert.get("status"),
                "alert": alert.get("labels", {}).get("alertname"),
                "service": alert.get("labels", {}).get("service"),
                "summary": alert.get("annotations", {}).get("summary"),
            }
            print(json.dumps(line, ensure_ascii=False), flush=True)

        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"ok":true}\n')

    def log_message(self, fmt, *args):
        # Access logs would drown the alert lines.
        return


if __name__ == "__main__":
    ThreadingHTTPServer(("0.0.0.0", 8080), Handler).serve_forever()
