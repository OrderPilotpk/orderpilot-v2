# Design: Calibrated Confidence and Conversation Quality Evaluation

## Confidence Calibration Model

The previous static constant:
```php
$confidence = ! empty($usedTools) ? 0.98 : 0.90;
```
is replaced with calibrated confidence reflecting verifiable execution state:

| Condition | Calibrated Confidence | Provenance Grounded |
|---|---|---|
| **Handoff Required** | `0.20` | `false` |
| **Factual Violation / Unsupported Claim** | `0.35` | `false` |
| **Language Degraded / Unresolved Quality Failure** | `0.65` | `true/false` |
| **Claims Repaired / Corrected** | `0.75` | `true` |
| **Standard Non-Menu / Amenities Bypass** | `0.88` | `true` |
| **Tool-Backed Grounded Database Match** | `0.95` | `true` |
| **Clean Baseline Text** | `0.85` | `true` |

## Provenance Telemetry

Every AI turn result includes structured provenance:
```json
{
  "confidence": 0.95,
  "confidence_type": "heuristic_calibrated",
  "provenance": {
    "grounded": true,
    "tool_count": 2,
    "factual_validation_status": "passed",
    "factual_violations_count": 0,
    "quality_repair_attempted": false,
    "quality_repair_succeeded": true,
    "language_degraded": false,
    "clarification_requested": false
  }
}
```

## Synthetic Evaluation Dataset & Metrics
Section 7 and 8 of the roadmap define key quality gates:
1. `factual_correctness_rate`: Proportion of menu pricing and item claims strictly matching database truth.
2. `clarification_rate`: Proper clarification triggers on ambiguous or incomplete queries without inventing details.
3. `task_completion_rate`: Ordering turns reaching unambiguous completion.
