#!/usr/bin/env bash
set -euo pipefail

# OrderPilot SageMaker ASR Staging Deployment Template
# Region: ap-south-1
# Account: 074494041605
# Endpoint: orderpilot-voice-asr-staging

AWS_REGION="${AWS_REGION:-ap-south-1}"
AWS_ACCOUNT_ID="${AWS_ACCOUNT_ID:-074494041605}"
ECR_REPO="orderpilot-voice-asr"
SHORT_SHA="$(git rev-parse --short HEAD 2>/dev/null || echo "latest")"
IMAGE_TAG="staging-${SHORT_SHA}"
MODEL_NAME="orderpilot-voice-asr-model-staging-${SHORT_SHA}"
CONFIG_NAME="orderpilot-voice-asr-config-staging-${SHORT_SHA}"
ENDPOINT_NAME="orderpilot-voice-asr-staging"
ROLE_ARN="arn:aws:iam::${AWS_ACCOUNT_ID}:role/OrderPilotSageMakerExecutionRole"

echo "== 1. Building and Pushing SageMaker Docker Container =="
docker build -t "${AWS_ACCOUNT_ID}.dkr.ecr.${AWS_REGION}.amazonaws.com/${ECR_REPO}:${IMAGE_TAG}" .
docker push "${AWS_ACCOUNT_ID}.dkr.ecr.${AWS_REGION}.amazonaws.com/${ECR_REPO}:${IMAGE_TAG}"

echo "== 2. Creating Versioned SageMaker Model Resource (${MODEL_NAME}) =="
aws sagemaker create-model \
    --region "${AWS_REGION}" \
    --model-name "${MODEL_NAME}" \
    --primary-container "Image=${AWS_ACCOUNT_ID}.dkr.ecr.${AWS_REGION}.amazonaws.com/${ECR_REPO}:${IMAGE_TAG}" \
    --execution-role-arn "${ROLE_ARN}"

echo "== 3. Creating Versioned SageMaker Endpoint Configuration (${CONFIG_NAME}) =="
aws sagemaker create-endpoint-config \
    --region "${AWS_REGION}" \
    --endpoint-config-name "${CONFIG_NAME}" \
    --production-variants "VariantName=AllTraffic,ModelName=${MODEL_NAME},InitialInstanceCount=1,InstanceType=ml.g4dn.xlarge"

echo "== 4. Deploying / Updating Stable SageMaker Endpoint (${ENDPOINT_NAME}) =="
aws sagemaker create-endpoint \
    --region "${AWS_REGION}" \
    --endpoint-name "${ENDPOINT_NAME}" \
    --endpoint-config-name "${CONFIG_NAME}" || aws sagemaker update-endpoint \
    --region "${AWS_REGION}" \
    --endpoint-name "${ENDPOINT_NAME}" \
    --endpoint-config-name "${CONFIG_NAME}"

echo "✅ SageMaker endpoint deployment initiated: ${ENDPOINT_NAME} (Config: ${CONFIG_NAME})"
