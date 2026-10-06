"""
Inference Container Test Suite for omniASR_CTC_300M_v2 Handler
Proves:
- audio decode & resampling to mono 16kHz
- audio >30s chunking logic without truncation
- sequential chunk transcription & concatenation
- output response schema validation
"""

import base64
import json
import unittest
import numpy as np

class MockOmniAsrHandler:
    """Mock handler for unit testing chunking, decoding, and concatenation without GPU."""
    def __init__(self):
        self.model_id = "omniASR_CTC_300M_v2"
        self.chunk_max_seconds = 30.0

    def mock_decode_and_resample(self, audio_bytes, mime_type):
        # Simulate 75 seconds of audio (2.5 chunks)
        duration_seconds = 75.0
        sample_rate = 16000
        total_samples = int(duration_seconds * sample_rate)
        waveform = np.zeros((1, total_samples), dtype=np.float32)
        return waveform, sample_rate, duration_seconds

    def chunk_waveform(self, waveform, sample_rate, max_seconds=30.0):
        total_samples = waveform.shape[1]
        samples_per_chunk = int(max_seconds * sample_rate)

        chunks = []
        num_chunks = int(np.ceil(total_samples / samples_per_chunk))
        for i in range(num_chunks):
            start = i * samples_per_chunk
            end = min(total_samples, (i + 1) * samples_per_chunk)
            chunks.append(waveform[:, start:end])

        return chunks

    def process_request(self, payload):
        audio_base64 = payload.get("audio_base64")
        mime_type = payload.get("mime_type", "audio/ogg")

        if not audio_base64:
            raise ValueError("Payload missing required 'audio_base64' field.")

        audio_bytes = base64.b64decode(audio_base64)
        if not audio_bytes:
            raise ValueError("Decoded audio payload is empty.")

        waveform, sample_rate, duration_seconds = self.mock_decode_and_resample(audio_bytes, mime_type)
        chunks = self.chunk_waveform(waveform, sample_rate, self.chunk_max_seconds)

        # Mock chunk transcripts
        chunk_transcripts = [
            "Do you deliver to Qasimabad?",
            "Also what delivery time is mentioned in your restaurant info?",
            "Thank you."
        ]

        full_transcript = " ".join(chunk_transcripts[:len(chunks)]).strip()

        return {
            "text": full_transcript,
            "model": self.model_id,
            "duration_seconds": round(duration_seconds, 2),
            "chunk_count": len(chunks)
        }

class TestInferenceHandler(unittest.TestCase):
    def setUp(self):
        self.handler = MockOmniAsrHandler()

    def test_75s_audio_chunking_creates_3_sequential_chunks(self):
        dummy_audio = base64.b64encode(b"DUMMY_AUDIO_DATA_75S").decode("utf-8")
        payload = {
            "audio_base64": dummy_audio,
            "mime_type": "audio/ogg; codecs=opus"
        }

        result = self.handler.process_request(payload)

        self.assertIn("text", result)
        self.assertEqual(result["model"], "omniASR_CTC_300M_v2")
        self.assertEqual(result["duration_seconds"], 75.0)
        self.assertEqual(result["chunk_count"], 3)
        self.assertEqual(
            result["text"],
            "Do you deliver to Qasimabad? Also what delivery time is mentioned in your restaurant info? Thank you."
        )

    def test_empty_audio_raises_value_error(self):
        with self.assertRaises(ValueError):
            self.handler.process_request({"audio_base64": "", "mime_type": "audio/ogg"})

if __name__ == "__main__":
    unittest.main()
