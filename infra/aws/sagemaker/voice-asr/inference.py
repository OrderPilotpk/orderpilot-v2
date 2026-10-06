"""
OrderPilot Managed AWS Speech-to-Text Inference Service
Model: omniASR_CTC_300M_v2 (Meta Omnilingual ASR)

SageMaker Real-Time Inference Container Contract:
- GET /ping -> HTTP 200 OK (only when pipeline is loaded) or HTTP 503 (when uninitialized)
- POST /invocations -> HTTP 200 OK with JSON response or HTTP 400/500 on inference failure
- Listens on port 8080
"""

import base64
import io
import json
import math
import os
import sys
import numpy as np

from handler import OmniAsrHandler, MODEL_ID, CHUNK_MAX_SECONDS, model_fn, transform_fn


class OmniAsrService(OmniAsrHandler):
    """SageMaker Inference Service wrapping OmniAsrHandler."""
    pass


def run_server(port=8080):
    from http.server import HTTPServer, BaseHTTPRequestHandler

    service_instance = OmniAsrService()
    try:
        service_instance.initialize()
    except Exception as e:
        print(f"Warning: ASR pipeline initialization failed at startup: {e}", file=sys.stderr)

    class SageMakerHttpHandler(BaseHTTPRequestHandler):
        def do_GET(self):
            if self.path == "/ping":
                if service_instance.pipeline is not None:
                    self.send_response(200)
                    self.send_header("Content-Type", "application/json")
                    self.end_headers()
                    self.wfile.write(json.dumps({"status": "Healthy"}).encode("utf-8"))
                else:
                    self.send_response(503)
                    self.send_header("Content-Type", "application/json")
                    self.end_headers()
                    self.wfile.write(json.dumps({"status": "Unhealthy", "error": "ASR pipeline uninitialized"}).encode("utf-8"))
            else:
                self.send_response(404)
                self.end_headers()

        def do_POST(self):
            if self.path == "/invocations":
                content_length = int(self.headers.get("Content-Length", 0))
                body = self.rfile.read(content_length)

                try:
                    payload = json.loads(body.decode("utf-8"))
                    result = service_instance.process_request(payload)
                    self.send_response(200)
                    self.send_header("Content-Type", "application/json")
                    self.end_headers()
                    self.wfile.write(json.dumps(result).encode("utf-8"))
                except Exception as e:
                    self.send_response(400)
                    self.send_header("Content-Type", "application/json")
                    self.end_headers()
                    self.wfile.write(json.dumps({"error": str(e)}).encode("utf-8"))
            else:
                self.send_response(404)
                self.end_headers()

        def log_message(self, format, *args):
            pass

    server = HTTPServer(("0.0.0.0", port), SageMakerHttpHandler)
    print(f"SageMaker Voice ASR Inference Server listening on port {port}...")
    server.serve_forever()


if __name__ == "__main__":
    port = int(os.environ.get("SAGEMAKER_HTTP_PORT", 8080))
    run_server(port)
