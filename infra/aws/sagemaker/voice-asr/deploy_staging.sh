#!/usr/bin/env bash
set -euo pipefail

# OrderPilot SageMaker ASR Staging Deployment Template
# Region: ap-south-1
# Account: 074494041605
# Endpoint: orderpilot-voice-asr-staging

AWS_REGION="${AWS_REGION:-ap-south-1}"
AWS_ACCOUNT_ID="${AWS_ACCOUNT_ID:-074494041605}"
ECR_REPO="orderpilot-voice-asr"
IMAGE_TAG="staging-latest"
MODEL_NAME="orderpilot-voice-asr-model-staging"
CONFIG_NAME="orderpilot-voice-asr-config-staging"
ENDPOINT_NAME="orderpilot-voice-asr-staging"
ROLE_ARN="arn:aws:iam::${AWS_ACCOUNT_ID}:role/OrderPilotSageMakerExecutionRole"
MODEL_S3_PATH="s3://orderpilot-artifacts-staging/models/omniASR_CTC_300M_v2.tar.gz"

echo "== 0. Packaging omniASR_CTC_300M_v2 Model Artifact =="
python prepare_model_artifact.py --output omniASR_CTC_300M_v2.tar.gz
if [ "${UPLOAD_MODEL_ARTIFACT:-true}" = "true" ]; then
    echo "Uploading model artifact to ${MODEL_S3_PATH}..."
    aws s3 cp omniASR_CTC_300M_v2.tar.gz "${MODEL_S3_PATH}"
fi

echo "== 1. Building and Pushing SageMaker Docker Container =="
docker build -t "${AWS_ACCOUNT_ID}.dkr.ecr.${AWS_REGION}.amazonaws.com/${ECR_REPO}:${IMAGE_TAG}" .
docker push "${AWS_ACCOUNT_ID}.dkr.ecr.${AWS_REGION}.amazonaws.com/${ECR_REPO}:${IMAGE_TAG}"

echo "== 2. Creating SageMaker Model Resource =="
aws sagemaker create-model \
    --region "${AWS_REGION}" \
    --model-name "${MODEL_NAME}" \
    --primary-container "Image=${AWS_ACCOUNT_ID}.dkr.ecr.${AWS_REGION}.amazonaws.com/${ECR_REPO}:${IMAGE_TAG},ModelDataUrl=${MODEL_S3_PATH}" \
    --execution-role-arn "${ROLE_ARN}" || true

echo "== 3. Creating SageMaker Endpoint Configuration =="
aws sagemaker create-endpoint-config \
    --region "${AWS_REGION}" \
    --endpoint-config-name "${CONFIG_NAME}" \
    --production-variants "VariantName=AllTraffic,ModelName=${MODEL_NAME},InitialInstanceCount=1,InstanceType=ml.g4dn.xlarge" || true

echo "== 4. Deploying SageMaker Endpoint =="
aws sagemaker create-endpoint \
    --region "${AWS_REGION}" \
    --endpoint-name "${ENDPOINT_NAME}" \
    --endpoint-config-name "${CONFIG_NAME}" || aws sagemaker update-endpoint \
    --region "${AWS_REGION}" \
    --endpoint-name "${ENDPOINT_NAME}" \
    --endpoint-config-name "${CONFIG_NAME}"

echo "✅ SageMaker endpoint deployment initiated: ${ENDPOINT_NAME}"
