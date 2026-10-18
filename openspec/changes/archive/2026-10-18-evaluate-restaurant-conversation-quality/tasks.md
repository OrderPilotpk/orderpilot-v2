# Tasks: Calibrate AI Confidence and Evaluate Conversation Quality

- [x] 1. Update `AgentRuntime.php` in `backend/app/Domain/AI/Runtime/AgentRuntime.php`
  - [x] 1.1 Remove constant hardcoded confidence (0.98 / 0.90)
  - [x] 1.2 Implement calibrated heuristic confidence calculation reflecting validation status, tool usage, and degradation
  - [x] 1.3 Add structured provenance metadata (`confidence_type`, `grounded`, `tool_count`, `clarification_requested`)
- [x] 2. Create quality evaluation test suite in `backend/tests/Feature/ConversationQualityEvaluationTest.php`
  - [x] 2.1 Test calibrated confidence reduction on factual violations and handoffs
  - [x] 2.2 Test high calibrated confidence on tool-grounded execution
  - [x] 2.3 Test non-hallucinatory clarification handling for ambiguous requests
  - [x] 2.4 Test amenities bypass confidence calibration
- [x] 3. Run regression test suites and verify compatibility
- [x] 4. Strictly validate and archive OpenSpec change
