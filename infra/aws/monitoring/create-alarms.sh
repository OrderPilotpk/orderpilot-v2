#!/usr/bin/env bash
# Creates (or updates) the OrderPilot production alarms: one SNS topic with an email subscription (and optional SMS),
# CloudWatch alarms for ECS, the load balancer and RDS, and two log metric filters with alarms on the app log group.
#
# IDEMPOTENT: every command overwrites by name (create-topic, put-metric-alarm, put-metric-filter) or returns the
# existing object (subscribe), so running it again with the same values changes nothing and with new values updates.
# It never deletes anything.
#
# Run it by hand, as the owner, with AWS credentials for the PRODUCTION account. It is NOT run by any workflow.
# See infra/aws/monitoring/README.md. First run it with DRY_RUN=1: that prints every AWS command and calls nothing.
#
#   DRY_RUN=1 AWS_REGION=ap-south-1 ... ./create-alarms.sh
#
# Required environment variables (the script stops and lists the missing ones):
#   AWS_REGION            region of the production stack, e.g. ap-south-1
#   ECS_CLUSTER           production ECS cluster name
#   ECS_API_SERVICE       production API service name
#   ECS_WORKER_SERVICE    production worker service name
#   ECS_SCHEDULER_SERVICE production scheduler service name
#   ALB_ARN_SUFFIX        load balancer dimension, e.g. app/orderpilot-alb/50dc6c495c0c9188
#                         (the part of the ALB ARN after "loadbalancer/")
#   TG_ARN_SUFFIX         API target group dimension, e.g. targetgroup/orderpilot-api/73e2d6bc24d8a067
#                         (the part of the target group ARN after ":")
#   RDS_INSTANCE_ID       RDS DB instance identifier
#   ALERT_EMAIL           address that receives every alarm (the subscription must be confirmed from the email)
# Optional:
#   ALERT_SMS             phone number in E.164 form, e.g. +923001234567 (SMS subscription; see the README about SMS)
#   SNS_TOPIC_NAME        default orderpilot-prod-alerts
#   LOG_GROUP             default /ecs/orderpilot-backend (the production application log group)
#   ALARM_PREFIX          default orderpilot-prod
#   API_MIN_RUNNING       default 2   (floor for the API running-task alarm, on top of "running < desired")
#   WORKER_MIN_RUNNING    default 3
#   SCHEDULER_MIN_RUNNING default 1
#   ALB_5XX_THRESHOLD     default 10  (target 5xx responses in 5 minutes)
#   ALB_P95_SECONDS       default 2   (p95 target response time)
#   RDS_CPU_PERCENT       default 80
#   RDS_MIN_FREE_GB       default 10  (free storage floor in GiB; set it to about 20 percent of the allocated storage)
#   RDS_MAX_CONNECTIONS   default 80  (connection count; set it to about 80 percent of the instance's max_connections)
#   LOG_ERROR_THRESHOLD   default 3   ("ProcessConversationMessage failed" lines in 5 minutes)
#   DRY_RUN               1 prints the commands and calls nothing
#
# The ECS "running < desired" alarms need CloudWatch Container Insights on the cluster. The script checks and tells
# you; it only switches it on when ENABLE_CONTAINER_INSIGHTS=1 (it adds a CloudWatch cost).

set -euo pipefail

DRY_RUN="${DRY_RUN:-0}"

missing=()
for name in AWS_REGION ECS_CLUSTER ECS_API_SERVICE ECS_WORKER_SERVICE ECS_SCHEDULER_SERVICE ALB_ARN_SUFFIX TG_ARN_SUFFIX RDS_INSTANCE_ID ALERT_EMAIL; do
  if [ -z "${!name:-}" ]; then missing+=("$name"); fi
done
if [ "${#missing[@]}" -gt 0 ]; then
  echo "ERROR: these environment variables are required and not set: ${missing[*]}" >&2
  echo "Read the header of this script or infra/aws/monitoring/README.md." >&2
  exit 1
fi

SNS_TOPIC_NAME="${SNS_TOPIC_NAME:-orderpilot-prod-alerts}"
LOG_GROUP="${LOG_GROUP:-/ecs/orderpilot-backend}"
ALARM_PREFIX="${ALARM_PREFIX:-orderpilot-prod}"
API_MIN_RUNNING="${API_MIN_RUNNING:-2}"
WORKER_MIN_RUNNING="${WORKER_MIN_RUNNING:-3}"
SCHEDULER_MIN_RUNNING="${SCHEDULER_MIN_RUNNING:-1}"
ALB_5XX_THRESHOLD="${ALB_5XX_THRESHOLD:-10}"
ALB_P95_SECONDS="${ALB_P95_SECONDS:-2}"
RDS_CPU_PERCENT="${RDS_CPU_PERCENT:-80}"
RDS_MIN_FREE_GB="${RDS_MIN_FREE_GB:-10}"
RDS_MAX_CONNECTIONS="${RDS_MAX_CONNECTIONS:-80}"
LOG_ERROR_THRESHOLD="${LOG_ERROR_THRESHOLD:-3}"
ALERT_SMS="${ALERT_SMS:-}"
ENABLE_CONTAINER_INSIGHTS="${ENABLE_CONTAINER_INSIGHTS:-0}"

for num in API_MIN_RUNNING WORKER_MIN_RUNNING SCHEDULER_MIN_RUNNING ALB_5XX_THRESHOLD ALB_P95_SECONDS RDS_CPU_PERCENT RDS_MIN_FREE_GB RDS_MAX_CONNECTIONS LOG_ERROR_THRESHOLD; do
  if ! [[ "${!num}" =~ ^[0-9]+$ ]]; then echo "ERROR: $num must be a whole number (got '${!num}')." >&2; exit 1; fi
done
RDS_MIN_FREE_BYTES=$(( RDS_MIN_FREE_GB * 1024 * 1024 * 1024 ))

# Every AWS call goes through run(): with DRY_RUN=1 it prints the command instead of executing it.
run() {
  if [ "$DRY_RUN" = "1" ]; then
    printf 'DRY_RUN:'; printf ' %q' "$@"; printf '\n'
  else
    "$@"
  fi
}
aws_() { run aws --region "$AWS_REGION" "$@"; }

echo "== OrderPilot production alarms (region $AWS_REGION, dry run: $DRY_RUN) =="

# 1. SNS topic and subscriptions -------------------------------------------------------------------------------------
if [ "$DRY_RUN" = "1" ]; then
  TOPIC_ARN="arn:aws:sns:${AWS_REGION}:<ACCOUNT_ID>:${SNS_TOPIC_NAME}"
  aws_ sns create-topic --name "$SNS_TOPIC_NAME"
else
  TOPIC_ARN=$(aws --region "$AWS_REGION" sns create-topic --name "$SNS_TOPIC_NAME" --query TopicArn --output text)
fi
echo "Topic: $TOPIC_ARN"
aws_ sns subscribe --topic-arn "$TOPIC_ARN" --protocol email --notification-endpoint "$ALERT_EMAIL"
if [ -n "$ALERT_SMS" ]; then
  aws_ sns subscribe --topic-arn "$TOPIC_ARN" --protocol sms --notification-endpoint "$ALERT_SMS"
else
  echo "No ALERT_SMS given: only the email subscription is created."
fi

# Helper: a plain alarm on one metric. Arguments: name, description, namespace, metric, statistic flag (--statistic or
# --extended-statistic), statistic, period, evaluation periods, datapoints, operator, threshold, treat-missing, then
# the dimensions (none for the log metrics, which have no dimensions).
alarm() {
  local name="$1" desc="$2" ns="$3" metric="$4" stat_flag="$5" stat="$6" period="$7" evals="$8" dp="$9" op="${10}" thr="${11}" missing="${12}"
  shift 12
  local dims=()
  if [ "$#" -gt 0 ]; then dims=(--dimensions "$@"); fi
  aws_ cloudwatch put-metric-alarm \
    --alarm-name "${ALARM_PREFIX}-${name}" \
    --alarm-description "$desc" \
    --namespace "$ns" --metric-name "$metric" \
    "$stat_flag" "$stat" \
    --period "$period" --evaluation-periods "$evals" --datapoints-to-alarm "$dp" \
    --comparison-operator "$op" --threshold "$thr" \
    --treat-missing-data "$missing" \
    ${dims[@]+"${dims[@]}"} \
    --alarm-actions "$TOPIC_ARN" --ok-actions "$TOPIC_ARN"
}

# 2. ECS running tasks below desired (metric math on Container Insights) ----------------------------------------------
cluster_insights=$(
  if [ "$DRY_RUN" = "1" ]; then echo "unknown"; else
    aws --region "$AWS_REGION" ecs describe-clusters --clusters "$ECS_CLUSTER" --include SETTINGS \
      --query "clusters[0].settings[?name=='containerInsights'].value | [0]" --output text 2>/dev/null || echo "unknown"
  fi
)
if [ "$cluster_insights" != "enabled" ] && [ "$cluster_insights" != "enhanced" ]; then
  echo "NOTE: Container Insights is '$cluster_insights' on cluster $ECS_CLUSTER. The ECS task-count alarms below only get data when it is enabled."
  if [ "$ENABLE_CONTAINER_INSIGHTS" = "1" ]; then
    aws_ ecs update-cluster-settings --cluster "$ECS_CLUSTER" --settings name=containerInsights,value=enabled
  else
    echo "      Enable it in the ECS console (cluster, Update cluster, Monitoring), or run this script again with ENABLE_CONTAINER_INSIGHTS=1."
  fi
fi

ecs_tasks_alarm() {
  local label="$1" service="$2" floor="$3" who="$4"
  local metrics
  metrics=$(printf '[
    {"Id":"missing","Expression":"IF(desired > %s, desired, %s) - running","Label":"%s tasks missing","ReturnData":true},
    {"Id":"running","MetricStat":{"Metric":{"Namespace":"ECS/ContainerInsights","MetricName":"RunningTaskCount","Dimensions":[{"Name":"ClusterName","Value":"%s"},{"Name":"ServiceName","Value":"%s"}]},"Period":60,"Stat":"Minimum"},"ReturnData":false},
    {"Id":"desired","MetricStat":{"Metric":{"Namespace":"ECS/ContainerInsights","MetricName":"DesiredTaskCount","Dimensions":[{"Name":"ClusterName","Value":"%s"},{"Name":"ServiceName","Value":"%s"}]},"Period":60,"Stat":"Maximum"},"ReturnData":false}
  ]' "$floor" "$floor" "$label" "$ECS_CLUSTER" "$service" "$ECS_CLUSTER" "$service")
  aws_ cloudwatch put-metric-alarm \
    --alarm-name "${ALARM_PREFIX}-ecs-${label}-tasks-below-desired" \
    --alarm-description "ECS service $service has fewer running tasks than max(desired, $floor) for 3 minutes. $who" \
    --metrics "$metrics" \
    --evaluation-periods 3 --datapoints-to-alarm 3 \
    --comparison-operator GreaterThanThreshold --threshold 0 \
    --treat-missing-data breaching \
    --alarm-actions "$TOPIC_ARN" --ok-actions "$TOPIC_ARN"
}
ecs_tasks_alarm api "$ECS_API_SERVICE" "$API_MIN_RUNNING" "Customers and restaurants may be getting errors."
ecs_tasks_alarm worker "$ECS_WORKER_SERVICE" "$WORKER_MIN_RUNNING" "Bot replies, WhatsApp sends and billing jobs are slow or stopped."
ecs_tasks_alarm scheduler "$ECS_SCHEDULER_SERVICE" "$SCHEDULER_MIN_RUNNING" "Statements, cleanups and bot:alert emails are stopped."

# 3. Load balancer ------------------------------------------------------------------------------------------------------
alarm alb-target-5xx "More than $ALB_5XX_THRESHOLD 5xx responses from the API tasks in 5 minutes." \
  AWS/ApplicationELB HTTPCode_Target_5XX_Count --statistic Sum 300 1 1 GreaterThanOrEqualToThreshold "$ALB_5XX_THRESHOLD" notBreaching \
  "Name=LoadBalancer,Value=$ALB_ARN_SUFFIX" "Name=TargetGroup,Value=$TG_ARN_SUFFIX"

alarm alb-unhealthy-hosts "At least one API target is unhealthy for 2 minutes." \
  AWS/ApplicationELB UnHealthyHostCount --statistic Maximum 60 2 2 GreaterThanOrEqualToThreshold 1 notBreaching \
  "Name=LoadBalancer,Value=$ALB_ARN_SUFFIX" "Name=TargetGroup,Value=$TG_ARN_SUFFIX"

alarm alb-healthy-hosts-below-floor "Fewer than $API_MIN_RUNNING healthy API targets for 3 minutes (no data counts as bad)." \
  AWS/ApplicationELB HealthyHostCount --statistic Minimum 60 3 3 LessThanThreshold "$API_MIN_RUNNING" breaching \
  "Name=LoadBalancer,Value=$ALB_ARN_SUFFIX" "Name=TargetGroup,Value=$TG_ARN_SUFFIX"

alarm alb-p95-latency "p95 API response time above $ALB_P95_SECONDS seconds for 5 of 5 minutes." \
  AWS/ApplicationELB TargetResponseTime --extended-statistic p95 60 5 5 GreaterThanThreshold "$ALB_P95_SECONDS" notBreaching \
  "Name=LoadBalancer,Value=$ALB_ARN_SUFFIX" "Name=TargetGroup,Value=$TG_ARN_SUFFIX"

# 4. RDS ------------------------------------------------------------------------------------------------------------------
alarm rds-cpu "RDS CPU above $RDS_CPU_PERCENT percent for 10 minutes." \
  AWS/RDS CPUUtilization --statistic Average 300 2 2 GreaterThanThreshold "$RDS_CPU_PERCENT" notBreaching \
  "Name=DBInstanceIdentifier,Value=$RDS_INSTANCE_ID"

alarm rds-free-storage "RDS free storage below $RDS_MIN_FREE_GB GiB." \
  AWS/RDS FreeStorageSpace --statistic Minimum 300 1 1 LessThanThreshold "$RDS_MIN_FREE_BYTES" notBreaching \
  "Name=DBInstanceIdentifier,Value=$RDS_INSTANCE_ID"

alarm rds-connections "RDS connections above $RDS_MAX_CONNECTIONS for 10 minutes (each API and worker process holds connections)." \
  AWS/RDS DatabaseConnections --statistic Maximum 300 2 2 GreaterThanThreshold "$RDS_MAX_CONNECTIONS" notBreaching \
  "Name=DBInstanceIdentifier,Value=$RDS_INSTANCE_ID"

# 5. Log metric filters and alarms ---------------------------------------------------------------------------------------
# These only see data once LOG_CHANNEL=stderr reaches the task definitions (OPS-001): the application then writes
# its errors to the log group. Before that, the alarms stay in INSUFFICIENT_DATA / OK.
aws_ logs put-metric-filter --log-group-name "$LOG_GROUP" \
  --filter-name "${ALARM_PREFIX}-critical" \
  --filter-pattern '"CRITICAL"' \
  --metric-transformations metricName=OrderPilotCriticalLogLines,metricNamespace=OrderPilot/Application,metricValue=1,defaultValue=0

aws_ logs put-metric-filter --log-group-name "$LOG_GROUP" \
  --filter-name "${ALARM_PREFIX}-bot-turn-failed" \
  --filter-pattern '"ProcessConversationMessage failed"' \
  --metric-transformations metricName=OrderPilotBotTurnFailed,metricNamespace=OrderPilot/Application,metricValue=1,defaultValue=0

alarm log-critical "Any CRITICAL line in the application log (for example a failed wallet commission). Read the log group $LOG_GROUP." \
  OrderPilot/Application OrderPilotCriticalLogLines --statistic Sum 60 1 1 GreaterThanOrEqualToThreshold 1 notBreaching
alarm log-bot-turn-failed "$LOG_ERROR_THRESHOLD or more bot turns failed in 5 minutes (ProcessConversationMessage failed)." \
  OrderPilot/Application OrderPilotBotTurnFailed --statistic Sum 300 1 1 GreaterThanOrEqualToThreshold "$LOG_ERROR_THRESHOLD" notBreaching

echo "== Done. =="
echo "Next: confirm the email subscription (click the link AWS sends to $ALERT_EMAIL), then send a test:"
echo "  aws --region $AWS_REGION sns publish --topic-arn $TOPIC_ARN --subject 'OrderPilot test alert' --message 'Test'"
