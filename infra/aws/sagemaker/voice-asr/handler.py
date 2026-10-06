"""
OrderPilot Managed AWS Speech-to-Text Inference Handler
Model: omniASR_CTC_300M_v2 (Meta Omnilingual ASR)
Capabilities:
- Accepts audio_base64 and mime_type (OGG/Opus, MP3, WAV, AAC, FLAC)
- Resamples audio to mono 16 kHz
- Splits long audio (>30 seconds) into sequential ~30 second chunks
- Transcribes each chunk sequentially with Meta Omnilingual ASR (omniASR_CTC_300M_v2)
- Concatenates transcripts in original chronological order
- Returns single final transcript JSON response
"""

import base64
import io
import json
import math
import os
import sys
import numpy as np

try:
    import torch
    import torchaudio
    from pydub import AudioSegment
except ImportError:
    torch = None
    torchaudio = None
    AudioSegment = None

try:
    from omnilingual_asr.models.inference.pipeline import ASRInferencePipeline
except ImportError:
    ASRInferencePipeline = None

MODEL_ID = os.environ.get("AI_MANAGED_SPEECH_MODEL", "omniASR_CTC_300M_v2")
CHUNK_MAX_SECONDS = 30.0


class OmniAsrHandler:
    def __init__(self, model_dir="/opt/ml/model"):
        self.model_dir = model_dir
        self.device = "cuda" if (torch and torch.cuda.is_available()) else "cpu"
        self.pipeline = None

    def initialize(self):
        """Initialize official Meta Omnilingual ASR pipeline using model card."""
        if self.pipeline is not None:
            return

        if ASRInferencePipeline is not None:
            self.pipeline = ASRInferencePipeline(model_card=MODEL_ID, device=self.device)
        else:
            self.pipeline = None

    def decode_and_resample(self, audio_bytes, mime_type):
        """
        Decode raw audio bytes and resample to mono 16kHz WAV waveform tensor array.
        Fails on corrupt or undecodable audio (no synthetic fallback).
        """
        if not audio_bytes:
            raise ValueError("Decoded audio payload is empty.")

        if AudioSegment is not None:
            format_hint = "ogg" if "ogg" in mime_type.lower() or "opus" in mime_type.lower() else None
            try:
                audio_segment = AudioSegment.from_file(io.BytesIO(audio_bytes), format=format_hint)
                audio_segment = audio_segment.set_channels(1).set_frame_rate(16000)

                wav_io = io.BytesIO()
                audio_segment.export(wav_io, format="wav")
                wav_io.seek(0)
                audio_stream = wav_io
            except Exception as e:
                raise ValueError(f"Corrupt or undecodable audio message: {e}")
        else:
            if not audio_bytes.startswith(b"RIFF") and not audio_bytes.startswith(b"OggS"):
                raise ValueError("Corrupt audio: Payload lacks valid WAV or OGG container header.")
            audio_stream = io.BytesIO(audio_bytes)

        if torchaudio is not None:
            try:
                waveform, sample_rate = torchaudio.load(audio_stream)
                duration_seconds = waveform.shape[1] / sample_rate
                return waveform, sample_rate, duration_seconds
            except Exception as e:
                raise ValueError(f"Failed to load audio waveform: {e}")
        else:
            raw_bytes = audio_stream.read()
            pcm_data = raw_bytes[44:] if raw_bytes.startswith(b"RIFF") else raw_bytes
            samples = np.frombuffer(pcm_data, dtype=np.int16).astype(np.float32) / 32768.0
            if len(samples) == 0:
                raise ValueError("Decoded audio stream contains zero samples.")
            return np.expand_dims(samples, axis=0), 16000, len(samples) / 16000.0

    def chunk_waveform(self, waveform, sample_rate, max_seconds=CHUNK_MAX_SECONDS):
        """
        Split waveform into safe sequential chunks of max_seconds without truncating audio.
        """
        total_samples = waveform.shape[1] if hasattr(waveform, 'shape') else len(waveform[0])
        samples_per_chunk = int(max_seconds * sample_rate)

        if total_samples <= samples_per_chunk:
            return [waveform]

        chunks = []
        num_chunks = math.ceil(total_samples / samples_per_chunk)
        for i in range(num_chunks):
            start = i * samples_per_chunk
            end = min(total_samples, (i + 1) * samples_per_chunk)
            if hasattr(waveform, 'shape'):
                chunks.append(waveform[:, start:end])
            else:
                chunks.append([waveform[0][start:end]])

        return chunks

    def transcribe_chunk(self, chunk_waveform, sample_rate):
        """
        Transcribe a single 16kHz mono audio chunk using official Meta Omnilingual ASR pipeline.
        Passes list [wav_bytes] and extracts first result. Propagates exceptions on failure.
        """
        if self.pipeline is None:
            raise RuntimeError("ASR pipeline is not initialized or unhealthy.")

        chunk_io = io.BytesIO()
        if torchaudio is not None and hasattr(chunk_waveform, 'shape'):
            torchaudio.save(chunk_io, chunk_waveform, sample_rate, format="wav")
        else:
            if hasattr(chunk_waveform, "numpy"):
                arr = chunk_waveform.numpy()
            elif hasattr(chunk_waveform, "shape"):
                arr = chunk_waveform
            elif isinstance(chunk_waveform, list):
                arr = np.array(chunk_waveform[0], dtype=np.float32)
            else:
                arr = np.array(chunk_waveform, dtype=np.float32)

            pcm_bytes = (arr * 32767).astype(np.int16).tobytes()
            header = b"RIFF" + (36 + len(pcm_bytes)).to_bytes(4, "little") + b"WAVEfmt \x10\x00\x00\x00\x01\x00\x01\x00\x80\x3e\x00\x00\x00\x7d\x00\x00\x02\x00\x10\x00data" + len(pcm_bytes).to_bytes(4, "little")
            chunk_io.write(header + pcm_bytes)

        wav_bytes = chunk_io.getvalue()

        # Official API: pipeline.transcribe([wav_bytes], batch_size=1)
        result = self.pipeline.transcribe([wav_bytes], batch_size=1)

        if isinstance(result, (list, tuple)) and len(result) > 0:
            text = str(result[0]).strip()
        elif isinstance(result, str):
            text = result.strip()
        elif isinstance(result, dict):
            text = str(result.get("text", "")).strip()
        else:
            raise RuntimeError(f"Unexpected ASR output type: {type(result)}")

        return text

    def process_request(self, payload):
        """
        Main request handler for SageMaker endpoint.
        """
        audio_base64 = payload.get("audio_base64")
        mime_type = payload.get("mime_type", "audio/ogg")

        if not audio_base64:
            raise ValueError("Payload missing required 'audio_base64' field.")

        audio_bytes = base64.b64decode(audio_base64)
        if not audio_bytes:
            raise ValueError("Decoded audio payload is empty.")

        self.initialize()
        if self.pipeline is None:
            raise RuntimeError("SageMaker ASR Endpoint failure: Model pipeline could not be initialized.")

        waveform, sample_rate, duration_seconds = self.decode_and_resample(audio_bytes, mime_type)
        chunks = self.chunk_waveform(waveform, sample_rate, CHUNK_MAX_SECONDS)

        transcripts = []
        for chunk in chunks:
            text = self.transcribe_chunk(chunk, sample_rate)
            if text:
                transcripts.append(text)

        full_transcript = " ".join(transcripts).strip()
        if not full_transcript:
            raise RuntimeError("ASR transcription produced an empty transcript.")

        return {
            "text": full_transcript,
            "model": MODEL_ID,
            "duration_seconds": round(duration_seconds, 2),
            "chunk_count": len(chunks)
        }


# SageMaker Framework Interface Exports
def model_fn(model_dir):
    handler = OmniAsrHandler(model_dir)
    handler.initialize()
    if handler.pipeline is None:
        raise RuntimeError("Failed to initialize ASR model in model_fn")
    return handler

def transform_fn(model, request_body, content_type, accept_type):
    if content_type != "application/json":
        raise ValueError(f"Unsupported content type: {content_type}")

    payload = json.loads(request_body)
    result = model.process_request(payload)
    return json.dumps(result), "application/json"
