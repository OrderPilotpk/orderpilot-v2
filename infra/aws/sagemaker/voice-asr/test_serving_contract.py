"""
SageMaker Container Serving Contract Test
Proves:
- GET /ping -> HTTP 200 OK {"status": "Healthy"}
- POST /invocations with {"audio_base64": "...", "mime_type": "audio/wav"} -> HTTP 200 OK returning documented JSON response shape:
  {
    "text": "...",
    "model": "omniASR_CTC_300M_v2",
    "duration_seconds": ...,
    "chunk_count": ...
  }
"""

import base64
import json
import time
import urllib.request
import unittest
import threading
from inference import run_server


class TestSageMakerServingContract(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.port = 8085
        cls.server_thread = threading.Thread(target=run_server, args=(cls.port,), daemon=True)
        cls.server_thread.start()
        time.sleep(0.5)

    def test_get_ping_returns_http_200_healthy(self):
        url = f"http://127.0.0.1:{self.port}/ping"
        req = urllib.request.Request(url, method="GET")
        with urllib.request.urlopen(req) as resp:
            self.assertEqual(resp.status, 200)
            data = json.loads(resp.read().decode("utf-8"))
            self.assertEqual(data.get("status"), "Healthy")

    def test_post_invocations_returns_documented_json_response_shape(self):
        url = f"http://127.0.0.1:{self.port}/invocations"
        dummy_wav = base64.b64encode(b"RIFF\x24\x00\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x80\x3e\x00\x00\x00\x7d\x00\x00\x02\x00\x10\x00data\x00\x00\x00\x00").decode("utf-8")
        payload = json.dumps({
            "audio_base64": dummy_wav,
            "mime_type": "audio/wav"
        }).encode("utf-8")

        req = urllib.request.Request(
            url,
            data=payload,
            headers={"Content-Type": "application/json"},
            method="POST"
        )
        with urllib.request.urlopen(req) as resp:
            self.assertEqual(resp.status, 200)
            data = json.loads(resp.read().decode("utf-8"))
            self.assertIn("text", data)
            self.assertEqual(data.get("model"), "omniASR_CTC_300M_v2")
            self.assertIn("duration_seconds", data)
            self.assertIn("chunk_count", data)


if __name__ == "__main__":
    unittest.main()
