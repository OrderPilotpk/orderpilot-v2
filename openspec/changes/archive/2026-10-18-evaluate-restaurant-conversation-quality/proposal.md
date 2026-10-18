# Proposal: Calibrate AI Confidence and Evaluate Conversation Quality

## Why
Audit finding F15 identified that `backend/app/Domain/AI/Runtime/AgentRuntime.php` emitted constant hardcoded AI confidence (`! empty($usedTools) ? 0.98 : 0.90`) regardless of whether factual validation failed, claims were repaired, language degraded, or handoffs occurred. Presenting static uncalibrated confidence creates a false impression of measured certainty across reporting and operational metrics. In Roadmap Stage 2B, confidence must be calibrated against actual execution evidence, structured provenance must be tracked, and conversation quality (factual correctness, clarification rate, task completion) must be evaluated with deterministic regression benchmarks.

## What Changes
1. **Calibrated Confidence & Quality Provenance**:
   - In `AgentRuntime.php`, replace hardcoded confidence with calibrated scoring reflecting factual validation outcomes, tool usage, language quality, and handoff status.
   - Tag all confidence metrics with `confidence_type: 'heuristic_calibrated'` and attach structured provenance metadata (`grounded`, `tool_count`, `factual_validation_status`, `quality_repair_attempted`, `clarification_requested`).
2. **Conversation Quality Evaluation Benchmark**:
   - Implement `ConversationQualityEvaluationTest` asserting measurable conversation quality across representative dialogue classes:
     - Factual correctness: menu pricing and availability grounded in DB facts.
     - Clarification rate: ambiguous or incomplete customer inquiries trigger non-hallucinatory clarifications rather than invented facts.
     - Task completion: multi-turn dialogue progression without stalled turns or invalid mutations.

## Non-Goals
- Introducing external LLM-as-a-judge telemetry services or non-deterministic online evaluation APIs.
- Replacing existing tenant-scoped database isolation.

## Impact
- `backend/app/Domain/AI/Runtime/AgentRuntime.php`: Emits calibrated confidence and provenance metadata.
- `backend/tests/Feature/ConversationQualityEvaluationTest.php`: New evaluation test suite.
