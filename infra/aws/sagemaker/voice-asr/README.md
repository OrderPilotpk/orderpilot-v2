# OrderPilot Managed AWS Voice ASR (SageMaker)

## Architecture Overview
OrderPilot uses Meta Omnilingual ASR (`omniASR_CTC_300M_v2`) hosted on AWS SageMaker for managed WhatsApp voice note transcription.

### Key Capabilities
- **Universal Multi-Tenant Support**: Accepts WhatsApp voice notes in English, Urdu, Sindhi, and 1600+ languages without needing pre-declared language information.
- **Audio Decoding & Resampling**: Converts incoming OGG/Opus and other formats to 16 kHz mono WAV.
- **Sequential Chunking**: Safe 30-second audio chunking for long voice notes without audio truncation.
- **Fail-Closed Security**: Zero fallback to Gemini in managed mode. Managed audio is transcribed via SageMaker and fed as text to AWS Bedrock (`apac.amazon.nova-lite-v1:0`).

## API Contract

### Request
```json
{
  "audio_base64": "<base64_encoded_ogg_opus_data>",
  "mime_type": "audio/ogg; codecs=opus"
}
```

### Response
```json
{
  "text": "Do you deliver to Qasimabad? Also what delivery time is mentioned in your restaurant info?",
  "model": "omniASR_CTC_300M_v2",
  "duration_seconds": 12.45,
  "chunk_count": 1
}
```

## IAM Execution Policy
The application task role (`OrderPilotStagingTaskRole`) requires the following IAM permission:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": [
        "sagemaker:InvokeEndpoint"
      ],
      "Resource": "arn:aws:sagemaker:ap-south-1:074494041605:endpoint/orderpilot-voice-asr-staging"
    }
  ]
}
```
