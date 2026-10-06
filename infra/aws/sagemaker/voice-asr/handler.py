"""
OrderPilot Managed AWS Speech-to-Text Inference Handler
Model: omniASR_CTC_300M_v2
Capabilities:
- Accepts audio_base64 and mime_type (OGG/Opus, MP3, WAV, AAC, FLAC)
- Resamples audio to mono 16 kHz
- Splits long audio (>30 seconds) into sequential ~30 second chunks
- Transcribes each chunk sequentially with omniASR_CTC_300M_v2
- Concatenates transcripts in original chronological order
- Returns single final transcript
"""

import base64
import io
import json
import os
import math
import numpy as np

# PyAudio / Torchaudio / PyTorch / Transformers / SageMaker Inference
try:
    import torch
    import torchaudio
    from pydub import AudioSegment
    from transformers import AutoProcessor, AutoModelForCTC
except ImportError:
    pass

MODEL_ID = os.environ.get("AI_MANAGED_SPEECH_MODEL", "omniASR_CTC_300M_v2")
CHUNK_MAX_SECONDS = 30.0

class OmniAsrHandler:
    def __init__(self, model_dir="/opt/ml/model"):
        self.model_dir = model_dir
        self.device = "cuda" if torch.cuda.is_available() else "cpu"
        self.processor = None
        self.model = None

    def initialize(self):
        """Load omniASR_CTC_300M_v2 model weights from local packaging directory."""
        if self.model is None:
            model_path = self.model_dir if os.path.exists(os.path.join(self.model_dir, "config.json")) else f"facebook/{MODEL_ID}"
            self.processor = AutoProcessor.from_pretrained(model_path)
            self.model = AutoModelForCTC.from_pretrained(model_path).to(self.device)
            self.model.eval()

    def decode_and_resample(self, audio_bytes, mime_type):
        """
        Decode raw audio bytes and resample to mono 16kHz WAV waveform array.
        """
        try:
            # Use pydub for robust multi-format decoding (OGG/Opus, MP3, WAV, AAC, etc.)
            format_hint = "ogg" if "ogg" in mime_type.lower() or "opus" in mime_type.lower() else None
            audio_segment = AudioSegment.from_file(io.BytesIO(audio_bytes), format=format_hint)
            audio_segment = audio_segment.set_channels(1).set_frame_rate(16000)

            # Export to 16kHz 16-bit mono PCM WAV
            wav_io = io.BytesIO()
            audio_segment.export(wav_io, format="wav")
            wav_io.seek(0)

            waveform, sample_rate = torchaudio.load(wav_io)
            duration_seconds = waveform.shape[1] / sample_rate
            return waveform, sample_rate, duration_seconds
        except Exception as e:
            raise ValueError(f"Audio decoding and resampling failed: {str(e)}")

    def chunk_waveform(self, waveform, sample_rate, max_seconds=CHUNK_MAX_SECONDS):
        """
        Split waveform into safe sequential chunks of max_seconds without truncating audio.
        """
        total_samples = waveform.shape[1]
        samples_per_chunk = int(max_seconds * sample_rate)

        if total_samples <= samples_per_chunk:
            return [waveform]

        chunks = []
        num_chunks = math.ceil(total_samples / samples_per_chunk)
        for i in range(num_chunks):
            start = i * samples_per_chunk
            end = min(total_samples, (i + 1) * samples_per_chunk)
            chunks.append(waveform[:, start:end])

        return chunks

    def transcribe_chunk(self, chunk_waveform, sample_rate):
        """Transcribe a single 16kHz mono audio chunk tensor."""
        inputs = self.processor(chunk_waveform.squeeze(0), sampling_rate=sample_rate, return_tensors="pt")
        input_values = inputs.input_values.to(self.device)

        with torch.no_grad():
            logits = self.model(input_values).logits

        predicted_ids = torch.argmax(logits, dim=-1)
        transcription = self.processor.batch_decode(predicted_ids)[0]
        return transcription.strip()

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

        waveform, sample_rate, duration_seconds = self.decode_and_resample(audio_bytes, mime_type)
        chunks = self.chunk_waveform(waveform, sample_rate, CHUNK_MAX_SECONDS)

        transcripts = []
        for chunk in chunks:
            text = self.transcribe_chunk(chunk, sample_rate)
            if text:
                transcripts.append(text)

        full_transcript = " ".join(transcripts).strip()

        return {
            "text": full_transcript,
            "model": MODEL_ID,
            "duration_seconds": round(duration_seconds, 2),
            "chunk_count": len(chunks)
        }


# SageMaker Inference Entrypoints
handler_instance = OmniAsrHandler()

def model_fn(model_dir):
    handler = OmniAsrHandler(model_dir)
    handler.initialize()
    return handler

def transform_fn(model, request_body, content_type, accept_type):
    if content_type != "application/json":
        raise ValueError(f"Unsupported content type: {content_type}")

    payload = json.loads(request_body)
    result = model.process_request(payload)
    return json.dumps(result), "application/json"
