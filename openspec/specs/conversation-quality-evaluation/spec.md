# conversation-quality-evaluation Specification

## Purpose
Evaluate and measure AI conversational quality across Pakistani restaurant ordering dialogues, ensuring calibrated confidence scoring, structured factual provenance, and non-hallucinatory customer responses.

## Requirements

### Requirement: Calibrated Confidence and Explicit Provenance
AI runtime turns MUST emit calibrated confidence scores that vary according to verified factual grounding, tool execution, and quality degradation. All emitted confidence MUST be labeled with `confidence_type: 'heuristic_calibrated'` and include structured provenance data.

#### Scenario: Factual violation reduces confidence
- Given an AI turn produces factual claims rejected by the catalog validator
- When the runtime packages the result
- Then the confidence score MUST be less than or equal to 0.40
- And provenance `grounded` MUST be false

#### Scenario: Tool-grounded factual reply has high calibrated confidence
- Given an AI turn executes database search tools and passes factual validation
- When the runtime packages the result
- Then the confidence score MUST be greater than or equal to 0.90
- And provenance `grounded` MUST be true

### Requirement: Quality Evaluation of Factual Grounding and Clarification
The system MUST be evaluated against representative restaurant dialogue categories (greetings, variant requests, pricing questions, ambiguous queries, and unavailable items) to ensure measured factual correctness and non-hallucinatory clarification behavior.

#### Scenario: Ambiguous item query prompts clarification with calibrated confidence
- Given a customer asks for a general item category with multiple flavors
- When the AI generates a clarification response
- Then clarification prompt MUST NOT assert an invented item price
- And provenance `clarification_requested` MUST be true
