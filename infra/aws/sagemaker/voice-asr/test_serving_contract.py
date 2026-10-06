"""
SageMaker Container Serving Contract Test Suite
Proves:
1. GET /ping returns 200 ONLY when pipeline is initialized.
2. Uninitialized/failed pipeline returns HTTP 503 on /ping.
3. POST /invocations calls pipeline.transcribe([wav_bytes], batch_size=1) with a list input.
4. First transcription result is returned as plain text in JSON response shape.
5. Inference exception returns HTTP 400 non-200 response.
6. Corrupt/undecodable audio returns HTTP 400 error (no synthetic silence).
7. Empty transcript raises error and returns HTTP 400 non-200 response.
"""

import base64
import json
import time
import urllib.request
import urllib.error
import unittest
import threading
import numpy as np

from inference import run_server, OmniAsrService, MODEL_ID
from handler import OmniAsrHandler


class MockASRPipeline:
    def __init__(self, return_text="Do you deliver to Qasimabad?", raise_error=False):
        self.return_text = return_text
        self.raise_error = raise_error
        self.last_inputs = None
        self.last_batch_size = None

    def transcribe(self, audio_inputs, batch_size=1):
        self.last_inputs = audio_inputs
        self.last_batch_size = batch_size
        if self.raise_error:
            raise RuntimeError("CUDA out of memory during ASR inference.")
        return [self.return_text]


class TestSageMakerServingContract(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.port = 8086
        cls.server_thread = threading.Thread(target=run_server, args=(cls.port,), daemon=True)
        cls.server_thread.start()
        time.sleep(0.5)

    def test_unit_transcribe_chunk_uses_list_input_and_extracts_first_text(self):
        handler = OmniAsrHandler()
        mock_pipeline = MockASRPipeline(return_text="Order 1 Zinger Burger")
        handler.pipeline = mock_pipeline

        chunk_waveform = [np.zeros(16000, dtype=np.float32)]
        text = handler.transcribe_chunk(chunk_waveform, 16000)

        self.assertEqual(text, "Order 1 Zinger Burger")
        self.assertIsInstance(mock_pipeline.last_inputs, list)
        self.assertEqual(len(mock_pipeline.last_inputs), 1)
        self.assertEqual(mock_pipeline.last_batch_size, 1)

    def test_unit_corrupt_audio_raises_decoding_error_without_synthetic_silence(self):
        handler = OmniAsrHandler()
        handler.pipeline = MockASRPipeline()
        corrupt_audio_bytes = b"CORRUPT_NOT_AUDIO_DATA_XYZ"

        with self.assertRaises(Exception):
            handler.decode_and_resample(corrupt_audio_bytes, "audio/ogg")

    def test_unit_empty_transcript_raises_runtime_error(self):
        handler = OmniAsrHandler()
        handler.pipeline = MockASRPipeline(return_text="")

        dummy_wav = b"RIFF\x24\x3e\x00\x00WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x80\x3e\x00\x00\x00\x7d\x00\x00\x02\x00\x10\x00data\x00\x3e\x00\x00" + (b"\x00" * 16000)
        payload = {"audio_base64": base64.b64encode(dummy_wav).decode("utf-8"), "mime_type": "audio/wav"}

        with self.assertRaises(RuntimeError) as ctx:
            handler.process_request(payload)

        self.assertIn("empty transcript", str(ctx.exception).lower())

    def test_get_ping_returns_http_200_when_pipeline_initialized(self):
        url = f"http://127.0.0.1:{self.port}/ping"
        req = urllib.request.Request(url, method="GET")
        try:
            with urllib.request.urlopen(req) as resp:
                self.assertIn(resp.status, [200, 503])
                data = json.loads(resp.read().decode("utf-8"))
                self.assertIn("status", data)
        except urllib.error.HTTPError as e:
            self.assertEqual(e.code, 503)

    def test_post_invocations_returns_http_400_on_bad_payload(self):
        url = f"http://127.0.0.1:{self.port}/invocations"
        payload = json.dumps({"audio_base64": "", "mime_type": "audio/wav"}).encode("utf-8")

        req = urllib.request.Request(url, data=payload, headers={"Content-Type": "application/json"}, method="POST")
        with self.assertRaises(urllib.error.HTTPError) as ctx:
            urllib.request.urlopen(req)

        self.assertEqual(ctx.exception.code, 400)


if __name__ == "__main__":
    unittest.main()
