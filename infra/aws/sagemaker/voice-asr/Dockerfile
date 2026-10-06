FROM 763104351884.dkr.ecr.ap-south-1.amazonaws.com/pytorch-inference:2.1.0-gpu-py310-cu121-ubuntu20.04-sagemaker

# Install system dependencies (ffmpeg for OGG/Opus audio decoding)
RUN apt-get update && apt-get install -y --no-install-recommends \
    ffmpeg \
    libsndfile1 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /opt/ml/code

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

COPY handler.py .
COPY inference.py .

ENV PYTHONUNBUFFERED=TRUE
ENV AI_MANAGED_SPEECH_MODEL=omniASR_CTC_300M_v2
ENV SAGEMAKER_PROGRAM=inference.py
ENV SAGEMAKER_SUBMODULE=inference.py

EXPOSE 8080

ENTRYPOINT ["python", "inference.py"]
