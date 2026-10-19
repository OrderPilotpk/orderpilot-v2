# Tasks

## 1. Recover gateway-event ingestion

- [x] 1.1 Add a backward-compatible gateway-event recovery migration and model casts/fillable fields; verify migration structure and existing rows remain readable.
- [x] 1.2 Implement atomic claim, bounded retry, and expired-lease recovery for durable gateway events; verify failed replay, completed duplicate, exhausted retry, and concurrent duplicate behavior in feature tests.
- [x] 1.3 Dispatch inbound AI processing after the enclosing database transaction commits; verify an immediate queue worker sees the inbound message and no job is dispatched after rollback.

## 2. Recover outbound delivery

- [x] 2.1 Classify unsuccessful WhatsApp send results and throw only retryable failures while retaining the persisted message/client identity; verify a transient failure retries to `sent` with one outbound row.
- [x] 2.2 Preserve explicit terminal failures and send-time human-takeover protection; verify disabled/disconnected/permanent failures do not retry and takeover suppresses an AI retry.

## 3. Verify transport boundaries

- [x] 3.1 Run gateway ingestion, message-status, and outbound transport feature tests and record actual database assertions in the P0 evidence report.
- [x] 3.2 Run `openspec validate recover-inbound-outbound-message-events --strict` and `git diff --check`; verify all change tasks are checked only after their stated tests pass.

## Workflow follow-up

- Do not archive or deploy this change without review and staging failure-injection evidence.
