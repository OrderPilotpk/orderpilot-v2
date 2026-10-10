# Dual Billing Contract Rollout Runbook

This runbook governs the first deployment that makes explicit billing contracts authoritative for commercial Pay Per Order processing. It does not authorize a deployment or a database write by itself.

## Preconditions

1. Take a staging database snapshot and record its identifier without placing credentials in logs.
2. Prove the snapshot can be restored into an isolated recovery database.
3. Record the currently deployed API, worker, and scheduler task-definition revisions.
4. Build the candidate image and use that same immutable image for migrations, classification, readiness, and later service promotion.
5. Confirm only an explicitly authorized operator can launch the write-enabled backfill task.

## Required order

### 1. Apply additive schema migrations

Run the existing one-off migration task. Do not promote API, worker, or scheduler services yet.

### 2. Run the read-only classification report

Inside a one-off task using the candidate image and staging runtime configuration:

```bash
php artisan billing:backfill-contracts
```

This is dry-run by default. Retain the complete aggregate counts and the task exit code.

### 3. Review classifications

- `SAFE_PPO` may be approved for the existing PPO backfill.
- `AMBIGUOUS` requires an explicit billing-model decision and must not be auto-converted.
- `UNCLASSIFIED` requires an explicit contract decision and must not be auto-converted.
- Any conflict or failure blocks rollout.

Reconcile the report to the approved active-business inventory before authorizing a write.

### 4. Apply only approved SAFE_PPO remediation

After separate human authorization, run in a controlled one-off task:

```bash
php artisan billing:backfill-contracts --apply
```

The command creates contracts only for businesses still classified `SAFE_PPO` at write time. Save the output, task ARN, image digest, operator, timestamp, and resulting contract count.

### 5. Re-run dry-run and readiness

```bash
php artisan billing:backfill-contracts
php artisan billing:assert-contract-rollout-ready
```

The readiness command must exit `0`. Any `SAFE_PPO_NEEDS_BACKFILL`, `AMBIGUOUS`, `UNCLASSIFIED_ACTIVE`, or `CONTRACT_CONFLICT` result for an active approved business blocks promotion.

### 6. Promote services

Only after the readiness gate passes may the candidate task definitions be promoted, in this order:

1. API
2. Worker
3. Scheduler
4. Scheduler singleton verification
5. API and billing smoke tests

## Failed-gate recovery

A failed gate can leave additive migrations applied while API, worker, and scheduler remain on their previous task definitions. This is the expected safe stop state.

- Do not automatically roll back financial migrations.
- Do not delete contracts created by an approved backfill if downstream financial processing has used them.
- Review the dry-run and readiness outputs, correct only the explicitly approved classification or data issue, and rerun both read-only checks.
- If the additive schema itself is unusable and no new financial writes have occurred, use the tested snapshot/restore procedure under incident approval.
- If financial writes have occurred, prefer a forward correction and preserve contract, ledger, statement, payment, and audit history.

## Evidence to retain

- Database snapshot and restore-drill evidence
- Candidate commit SHA and container image digest
- Migration task ARN and exit code
- Dry-run classification output
- Human approval for each SAFE_PPO remediation batch
- Apply task ARN, output, and exit code
- Readiness task ARN, complete output, rollout timestamp, and exit code
- Pre- and post-backfill contract counts
- Promoted task-definition revisions
- Scheduler singleton and smoke-test results
