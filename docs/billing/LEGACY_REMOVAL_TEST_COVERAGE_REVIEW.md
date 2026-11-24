# Legacy weekly billing removal: deleted-test coverage review

Branch `refactor/remove-legacy-weekly-billing-backend` against base `cd83718`. Test methods present at base and absent now: **276** (241 weekly-only, 35 pay-as-you-go invariants that were exercised through the weekly or mixed path). Methods that were trimmed (a weekly segment removed, PAYG assertions kept) are not listed because they still exist.

Class **a** = weekly-only behaviour (statements, weekly payments, reminders, account-limit exposure from statements, weekly policy, billing-mode switch, weekly plan entitlements and trial lock-outs). Class **b** = a PAYG / wallet / ledger / commission / approval / entitlement / tenant-isolation invariant. Every (b) row names the test that covers it now, or the test added in this review.

## Restored from base (kept, adapted to a charged-fee exposure fixture)

`Feature/CommercialAccountLimitTest.php`: 11 of 14 tests (config lifecycle, validation and audit, threshold and headroom math, multi-currency isolation, tenant read isolation and operator denial, no enforcement on limit exceeded, atomic mutation and audit, currency preservation, control-currency comparison, other-currency exposure, no duplicate rows, contract hardening). The 3 tests built on statements, payments and adjustments stay removed.

## Tests added in this review

- Feature/CommercialBillingPaygReadsTest.php (new, 6 tests): SuperAdmin order detail snapshot + isolation, SuperAdmin overview accrual over a half-open UTC period without statement figures, business detail current-price resolution, restaurant orders isolation + retired weekly endpoints answering truthfully, SuperAdmin notification list (top-ups only, capped at 10, real count, 403), restaurant overview rate and fees without internal AI figures
- Feature/CommercialBillingCoreTest::only_a_held_whatsapp_ai_order_is_charged_and_every_other_source_or_state_is_free_or_excluded
- Feature/CommercialOrderBillingReconcileRecoveryTest (4 new): missed free-source order recovered once; missed for days vs --since; WhatsApp AI order without a hold waits for review; no pricing yet stays pending then completes
- Feature/CommercialAccountRestrictionTest::exposure_falling_below_the_limit_does_not_auto_unrestrict
- Feature/CommercialAccountLimitTest (11 restored tests)
- Feature/CommercialPlatformPolicyAuditTest::superadmin_can_list_receiving_account_audits_newest_first (adapted)
- Feature/PaygConversionAndOverrideTest::a_price_a_superadmin_sets_for_a_restaurant_is_recorded_as_an_override_that_a_global_change_never_touches
- Feature/PrepaidAccessPolicyTest::qr_and_web_stay_open_after_the_trial_for_a_payg_restaurant_but_not_for_a_suspended_one
- Feature/Phase6/CanonicalEntitlementsTest::api_bot_and_dashboard_read_the_same_decision_for_every_feature
- Feature/PremiumFeatureLockTest::feature_flags_are_exposed_for_the_workspace_and_for_me_and_agree; other_tenants_and_lower_roles_stay_locked_out_of_premium_apis
- Feature/SuperAdminTest::test_superadmin_can_toggle_business_ai_and_status
- Feature/SuperAdminDirectCreationPrepaidTest::a_pending_direct_creation_gets_no_trial_and_no_pricing_until_it_is_approved
- PostgresConcurrency/PostgresCommercialBillingConcurrencyTest (2 ported to PAYG): concurrent billing of one order is idempotent; missing-pricing race creates one pending entry that is completed later

Also added: `CommercialOrderBillingReconcileRecoveryTest::a_missed_whatsapp_ai_order_whose_commission_was_never_held_waits_for_review_and_is_never_silently_free`.

## Invariant checklist (where each is covered now)

| Invariant | Covered by |
|---|---|
| Commission pinned at order creation; 0% for an order created in the trial | Phase3/CommissionAdmissionRefundTest::an_order_created_in_the_trial_keeps_zero_percent_when_completed_after_it; PrepaidWalletTest::the_trial_to_paid_boundary_follows_the_version_in_force_at_acceptance |
| Exact half-up commission, discount before rate, no hidden cap | Phase3/CommissionAdmissionRefundTest (rounding, 5% of discounted items, large order without a cap) |
| Hold / settle / release / reverse exact-once and idempotent | PrepaidWalletTest, WalletOrderIntegrationTest, PostgresWalletConcurrencyTest, PostgresCommissionConcurrencyTest |
| Commission refund (full reversal) exactly once | Phase3/CommissionAdmissionRefundTest::a_superadmin_refunds_the_full_commission_exactly_once_and_the_order_is_unchanged and the duplicate-key tests |
| Negative wallet after a reversal; zero-fee trial orders still accepted; positive-cost orders refused | Phase9/PrepaidAdminReadTest, Phase7/CommercialAccessLifecycleTest, WalletTopUpTest (reversal below zero), Phase3 admission tests |
| Top-up verify / reject / reverse; one bank reference or proof claimed once | WalletTopUpTest; PostgresWalletConcurrencyTest::parallel_claims_of_one_payment_reference_by_different_restaurants_create_one_claim |
| Approval = 14-day trial + PAYG pricing pinned, atomic, one approval instant | ApprovalAppliesCommercialPricingTest; Phase2/ApprovalPricingInvariantTest (registration and direct paths) |
| Tenant isolation on SuperAdmin and restaurant billing reads | CommercialBillingPaygReadsTest; CommercialBillingApiTest::cross_business_resources_are_not_retrievable; CommercialAccountLimitTest::tenant_read_contract_isolation_and_operator_denial |
| Order intake restriction guard | CommercialAccountRestrictionTest (12 tests + the added no-auto-unrestrict test) |
| SuperAdmin per-restaurant price stays an override | PaygConversionAndOverrideTest (added test and the scheduled-override test) |

## Every removed test

| Removed test (file::method) | Class | Why weekly-only, or where the invariant is covered now | Added test |
|---|---|---|---|
| Feature/AdversarialArchitectureHardeningTest.php::test_feature_subscription_fail_closed_behavior_for_no_plan_unknown_plan_and_overrides | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/ApprovalAppliesCommercialPricingTest.php::test_a_pending_restaurant_that_already_has_a_price_is_refused_not_approved_onto_weekly_billing | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/ApprovalAppliesCommercialPricingTest.php::test_with_payg_onboarding_off_the_approval_is_refused_and_nothing_is_written | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/AuthTest.php::test_multi_business_user_can_login_when_one_business_is_expired_and_another_is_active | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/CommercialAccountLimitTest.php::test_adjustments_accrual_clamping_and_debt_protection | a | weekly exposure built from statements, payments or adjustments (the account-limit config itself is live: 11 of 14 tests were restored, see below) |  |
| Feature/CommercialAccountLimitTest.php::test_finalized_outstanding_and_payment_interactions | a | weekly exposure built from statements, payments or adjustments (the account-limit config itself is live: 11 of 14 tests were restored, see below) |  |
| Feature/CommercialAccountLimitTest.php::test_unbilled_fees_and_statement_membership_double_count_prevention | a | weekly exposure built from statements, payments or adjustments (the account-limit config itself is live: 11 of 14 tests were restored, see below) |  |
| Feature/CommercialAccountRestrictionTest.php::test_payment_lowering_exposure_does_not_auto_unrestrict | b | manual restriction is never lifted automatically | CommercialAccountRestrictionTest::exposure_falling_below_the_limit_does_not_auto_unrestrict |
| Feature/CommercialAccountingTest.php::test_adjustment_retry_and_cross_business_references_are_safe | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_adjustments_are_append_only_exact_and_audited | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_collection_reversal_restores_outstanding_without_mutating_original | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_collections_support_partial_full_retry_overpayment_and_append_only_reversal | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_cross_business_statement_and_collection_mutations_are_rejected | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_finalized_statement_membership_freezes_entry_linked_adjustments_and_preserves_idempotency | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_negative_refund_positive_correction_and_reversal_preserve_original_fee | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAccountingTest.php::test_statement_aggregates_only_charged_entries_and_finalization_freezes_snapshot | a | statements, collections and adjustments accounting |  |
| Feature/CommercialAdminReceivablesAndOverviewTest.php::test_businesses_receivables_and_filtering_and_sorting | a | weekly receivables, overdue and statement filters of the removed businesses list |  |
| Feature/CommercialAdminReceivablesAndOverviewTest.php::test_current_pricing_version_resolution_authoritative_server_side | b | version in force chosen by the server | Feature/CommercialBillingPaygReadsTest.php::business_detail_resolves_the_current_price_on_the_server_and_carries_no_weekly_figures |
| Feature/CommercialAdminReceivablesAndOverviewTest.php::test_overview_receivables_and_accrued_fee_semantics | a | weekly receivables, overdue and statement filters of the removed businesses list |  |
| Feature/CommercialAdminReceivablesAndOverviewTest.php::test_period_receivable_decoupling_and_amount_due_filter_and_sort | a | weekly receivables, overdue and statement filters of the removed businesses list |  |
| Feature/CommercialBillingAdminApiTest.php::test_commercial_overview_separates_order_accrual_and_statement_accounting | b | SuperAdmin commercial read (tenant isolation, order snapshot, accrual) | Feature/CommercialBillingPaygReadsTest.php::superadmin_overview_accrues_charged_fees_over_a_half_open_utc_period_and_reports_no_statement_figures |
| Feature/CommercialBillingAdminApiTest.php::test_postgres_safe_outstanding_only_filter | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/CommercialBillingAdminApiTest.php::test_statement_fallback_filters_and_adjustment_reversal_are_exposed_safely | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/CommercialBillingAdminApiTest.php::test_superadmin_order_detail_returns_business_scoped_historical_snapshots | b | SuperAdmin commercial read (tenant isolation, order snapshot, accrual) | Feature/CommercialBillingPaygReadsTest.php::superadmin_order_detail_returns_business_scoped_historical_snapshots (snapshot fields + 404 across businesses + 403 for non-SuperAdmin) |
| Feature/CommercialBillingAdminApiTest.php::test_superadmin_reads_real_global_and_business_commercial_data | b | SuperAdmin commercial read (tenant isolation, order snapshot, accrual) | Feature/CommercialBillingPaygReadsTest.php::superadmin_overview_accrues_charged_fees... and business_detail_resolves_the_current_price_on_the_server... |
| Feature/CommercialBillingApiTest.php::test_overview_uses_real_entries_rate_and_exact_estimate_without_internal_ai_fields | b | restaurant overview read | Feature/CommercialBillingPaygReadsTest.php::the_restaurant_overview_shows_its_real_rate_and_this_months_charged_fees_and_nothing_internal |
| Feature/CommercialBillingApiTest.php::test_statement_list_and_detail_are_read_only_commercial_data | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/CommercialBillingCoreTest.php::test_billable_sources_are_normalized_and_non_billable_sources_are_excluded | b | weekly path replaced | CommercialBillingCoreTest::only_a_held_whatsapp_ai_order_is_charged_and_every_other_source_or_state_is_free_or_excluded (held WhatsApp AI charged = hold; web/qr free; manual sources, test and cancelled orders excluded) |
| Feature/CommercialBillingCoreTest.php::test_exact_value_and_round_half_up_fee_are_snapshot_based | b | Feature/Phase3/CommissionAdmissionRefundTest.php::the_discount_is_applied_before_the_rate_and_the_fee_rounds_half_up (PAYG, exact half-up); Feature/PrepaidWalletTest.php::a_pricing_change_while_an_order_is_open_does_not_change_that_orders_fee (snapshot pinning) | CommercialBillingCoreTest::only_a_held_whatsapp_ai_order_is_charged_and_every_other_source_or_state_is_free_or_excluded |
| Feature/CommercialBillingCoreTest.php::test_missing_pricing_is_pending_and_reconciliation_can_later_charge_once | b | weekly path replaced | CommercialOrderBillingReconcileRecoveryTest::an_order_with_no_pricing_yet_stays_pending_and_is_processed_once_pricing_exists |
| Feature/CommercialBillingPeriodBoundaryTest.php::test_commercial_overview_and_businesses_use_consistent_half_open_boundaries | b | UTC [start,end) boundaries of the accrual | Feature/CommercialBillingPaygReadsTest.php::superadmin_overview_accrues_charged_fees_over_a_half_open_utc_period_and_reports_no_statement_figures |
| Feature/CommercialBillingReminderTest.php::test_business_local_due_date_formatting_for_negative_utc_offset_new_york | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_business_local_due_date_formatting_for_positive_utc_offset_karachi | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_business_timezone_boundaries_are_respected | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_cadence_fields_are_immutable_and_return_422 | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_command_does_nothing_when_reminders_are_disabled_while_preserving_existing_events | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_conflict_safe_idempotent_creation_inside_active_db_transaction | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_default_reminders_enabled_and_fixed_cadence_exposed | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_due_created_on_due_date | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_finalizing_with_reminders_disabled_creates_no_bill_ready_event | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_finalizing_with_reminders_enabled_creates_exactly_one_bill_ready_event | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_full_pending_payment_coverage_suppresses_aggressive_unpaid_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_full_pending_payment_in_different_currency_does_not_suppress_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_fully_paid_statement_generates_no_future_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_missed_run_on_day_plus_8_creates_overdue_7_only_without_backfilling_earlier_stages | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_no_pending_payment_creates_standard_reminder | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_non_superadmin_cannot_access_superadmin_reminders_endpoint | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_operator_is_denied_access_to_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_overdue_3_created_on_day_plus_3 | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_overdue_7_created_on_day_plus_7 | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_owner_and_manager_can_read_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_partial_pending_payment_creates_reminder_with_partial_context_without_reducing_accounting_due | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_pending_payment_rejection_resumes_only_highest_current_applicable_stage | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_pre_due_created_two_days_before_due_date | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_re_enabling_reminders_does_not_retroactively_create_bill_ready_event | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_reminder_event_model_is_immutable_against_updates_and_deletes | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_repeated_command_execution_does_not_duplicate_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_repeated_finalize_does_not_duplicate_bill_ready_event | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_reversal_restoring_outstanding_allows_next_current_stage | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_simulated_unique_race_is_handled_gracefully | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_superadmin_can_read_business_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_superadmin_can_toggle_reminders_with_audit | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_tenant_isolation_is_enforced_on_reminders | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialBillingReminderTest.php::test_verified_partial_payment_reduces_reminder_amount_due_minor_to_current_outstanding | a | weekly bill reminders (bill-ready, pre-due, overdue) and their policy |  |
| Feature/CommercialOrderBillingReconcileRecoveryTest.php::test_an_order_missed_for_days_is_still_recovered_by_default | b | weekly path (entry charged without a wallet hold) | CommercialOrderBillingReconcileRecoveryTest::an_order_missed_for_days_is_recovered_by_default_and_an_older_one_only_with_since (+ a_missed_whatsapp_ai_order_whose_commission_was_never_held_waits_for_review_and_is_never_silently_free) |
| Feature/CommercialOrderBillingReconcileRecoveryTest.php::test_pending_missing_pricing_entry_is_retried_when_pricing_added | b | weekly path (entry charged without a wallet hold) | CommercialOrderBillingReconcileRecoveryTest::an_order_with_no_pricing_yet_stays_pending_and_is_processed_once_pricing_exists (+ a_missed_whatsapp_ai_order_whose_commission_was_never_held_waits_for_review_and_is_never_silently_free) |
| Feature/CommercialOrderBillingReconcileRecoveryTest.php::test_recent_completed_order_without_entry_is_recovered_by_default_invocation | b | weekly path (entry charged without a wallet hold) | CommercialOrderBillingReconcileRecoveryTest::a_missed_free_source_order_is_recovered_by_default_as_an_excluded_entry_with_no_fee (+ a_missed_whatsapp_ai_order_whose_commission_was_never_held_waits_for_review_and_is_never_silently_free) |
| Feature/CommercialOrderBillingReconcileRecoveryTest.php::test_since_option_can_recover_older_order | b | weekly path (entry charged without a wallet hold) | CommercialOrderBillingReconcileRecoveryTest::an_order_missed_for_days_is_recovered_by_default_and_an_older_one_only_with_since (+ a_missed_whatsapp_ai_order_whose_commission_was_never_held_waits_for_review_and_is_never_silently_free) |
| Feature/CommercialPaymentApiTest.php::test_owner_and_manager_can_submit_and_read_pending_payments_without_settlement | a | restaurant statement payments (submit/verify/reject/reverse) |  |
| Feature/CommercialPaymentApiTest.php::test_superadmin_can_filter_inspect_verify_reject_and_reverse_payments | a | restaurant statement payments (submit/verify/reject/reverse) |  |
| Feature/CommercialPaymentApiTest.php::test_superadmin_domain_conflicts_and_missing_reasons_return_validation_errors | a | restaurant statement payments (submit/verify/reject/reverse) |  |
| Feature/CommercialPaymentApiTest.php::test_tenant_cannot_verify_reject_or_reverse_payments | a | restaurant statement payments (submit/verify/reject/reverse) |  |
| Feature/CommercialPaymentApiTest.php::test_tenant_submission_is_idempotent_scoped_and_operator_cannot_use_payment_endpoints | a | restaurant statement payments (submit/verify/reject/reverse) |  |
| Feature/CommercialPaymentLifecycleTest.php::test_legacy_collection_and_verified_payment_are_combined_without_double_counting | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_one_payment_can_be_allocated_across_multiple_finalized_statements | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_one_statement_can_receive_multiple_verified_payments | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_payment_allocations_are_append_only_and_reversal_preserves_them | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_rejected_payment_has_no_allocations_and_cannot_be_verified | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_rejection_requires_reason_preserves_statement_and_cannot_later_verify | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_reversal_restores_outstanding_preserves_allocations_and_is_idempotent | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_second_business_can_reuse_payment_idempotency_key | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_submission_idempotency_key_is_bound_to_normalized_payment_intent | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_submission_is_pending_idempotent_audited_and_does_not_settle_statement | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_verification_rejects_cross_business_open_and_currency_mismatched_statements | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_verification_rejects_invalid_totals_duplicate_statements_and_overallocation | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_verified_partial_payment_reduces_outstanding_and_retry_cannot_duplicate_allocation | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentLifecycleTest.php::test_verified_payment_replay_requires_the_original_allocation_set | a | statement payment allocation and reversal |  |
| Feature/CommercialPaymentProofTest.php::test_allowed_signatures_are_accepted_and_invalid_files_are_rejected | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPaymentProofTest.php::test_default_or_explicit_public_disk_configuration_fails_before_proof_is_stored | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPaymentProofTest.php::test_owner_and_manager_can_upload_private_pending_payment_proofs_without_settlement | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPaymentProofTest.php::test_proof_is_idempotent_append_only_and_audited_once | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPaymentProofTest.php::test_proof_read_models_and_private_retrieval_are_tenant_scoped | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPaymentProofTest.php::test_proof_storage_falls_back_to_private_default_and_explicit_disk_overrides_it | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPaymentProofTest.php::test_proofs_remain_retrievable_after_verification_or_rejection_but_cannot_be_replaced | a | statement payment proofs (wallet top-up proofs are covered by WalletTopUpTest) |  |
| Feature/CommercialPlatformPolicyAuditTest.php::test_superadmin_can_list_policy_update_and_receiving_account_audits_newest_first | b | receiving-account audit order | CommercialPlatformPolicyAuditTest::superadmin_can_list_receiving_account_audits_newest_first (renamed; the policy-update half is weekly-only) |
| Feature/CommercialPlatformPolicyTest.php::test_empty_mutation_without_mutable_fields_is_rejected_without_creating_audit | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_existing_finalized_due_at_remains_unchanged_and_future_uses_new_terms | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_existing_restaurant_pricing_versions_remain_unchanged | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_get_policy_returns_unconfigured_defaults_without_fabricating_values | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_incomplete_pricing_template_remains_unconfigured | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_invalid_eligible_components_rejected | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_invalid_payment_terms_rejected | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_invalid_rate_is_rejected | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_non_superadmin_cannot_access_or_mutate_policy | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_patch_updates_policy_and_records_audit | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_payment_terms_falls_back_when_no_db_setting_exists | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_payment_terms_reset_to_null_falls_back_to_config_and_preserves_finalized_statements | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_pdf_generation_enabled_rejects_null | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_pdf_toggle_persists_independently | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_pricing_template_reset_to_null_unconfigures_template_without_affecting_restaurant_pricing | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_reason_is_required_for_patch | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_reset_to_null_audits_old_and_new_values_properly | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialPlatformPolicyTest.php::test_weekly_schedule_cannot_be_mutated | a | weekly pricing template, payment terms, PDF and reminder policy |  |
| Feature/CommercialReceivingAccountTest.php::test_finalization_with_zero_configured_destinations_snapshots_empty_array | a | receiving-account snapshots frozen into finalized statements |  |
| Feature/CommercialReceivingAccountTest.php::test_historical_null_statement_snapshot_remains_null | a | receiving-account snapshots frozen into finalized statements |  |
| Feature/CommercialReceivingAccountTest.php::test_statement_finalization_snapshots_active_destinations_immutably | a | receiving-account snapshots frozen into finalized statements |  |
| Feature/CommercialReceivingAccountTest.php::test_statement_snapshot_regression_after_method_switch_preserves_old_snapshot | a | receiving-account snapshots frozen into finalized statements |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_actual_migration_up_aborts_before_ddl_or_historical_total_rewrites_for_invalid_legacy_statement | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_actual_migration_up_backfills_legacy_membership_due_date_and_preserves_financial_totals | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_accepts_a_healthy_finalized_statement | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_rejects_a_billable_order_count_mismatch | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_rejects_a_gross_fee_mismatch | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_rejects_an_eligible_value_mismatch | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_rejects_cross_business_entries | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_rejects_currency_mismatches | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementMembershipMigrationTest.php::test_preflight_rejects_missing_and_cross_business_entries | a | statement membership backfill migration preflight |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_checksum_mismatch_returns_unavailable_and_triggers_safe_regeneration | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_failed_document_not_downloadable | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_file_response_headers_and_signature | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_generating_document_not_downloadable | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_invalid_pdf_signature_returns_unavailable_and_triggers_safe_regeneration | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_manager_can_download_own_ready_pdf | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_missing_document_not_downloadable | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_normal_tenant_cannot_call_superadmin_route | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_open_statement_cannot_download_pdf | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_operator_is_forbidden_from_downloading_pdf | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_owner_can_download_own_ready_pdf | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_queued_document_not_downloadable | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_ready_metadata_with_missing_object_returns_unavailable_and_triggers_regeneration | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_ready_pdf_remains_downloadable_after_platform_toggle_disabled | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_statement_metadata_does_not_expose_storage_internals | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_superadmin_can_download_ready_pdf | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_superadmin_mismatched_business_statement_route_cannot_return_file | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_tenant_a_cannot_download_tenant_b_pdf | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_tenant_a_cannot_infer_tenant_b_document_through_nested_route | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfDownloadTest.php::test_unauthenticated_request_is_rejected | a | weekly statement PDF download |  |
| Feature/CommercialStatementPdfTest.php::test_business_local_date_rendering_uses_snapshot_timezone_even_if_business_timezone_mutates | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_document_snapshot_immutability | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_enabling_toggle_does_not_create_documents_for_previously_finalized_statements | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_failed_document_can_be_atomically_reclaimed_for_retry | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_failure_handling_and_recovery_flow | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_idempotency_repeated_finalize_does_not_duplicate_document | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_multi_rate_orders_are_stored_truthfully_in_document_snapshot | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_pdf_generation_flow_creates_valid_pdf_and_updates_status_to_ready | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_pricing_rate_truthfulness_single_and_multi_rate | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_private_disk_enforcement_rejects_public_disk | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_ready_with_missing_file_regenerates | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_recent_generating_document_is_not_reclaimed_by_concurrent_worker | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_recovery_command_dispatches_old_queued_and_stale_generating_documents | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_recovery_command_does_not_create_documents_for_historical_statements | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_recovery_command_enforces_batch_limit_across_queued_and_stale_generating | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_stale_generating_document_can_be_reclaimed_after_timeout | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_statement_read_metadata_exposes_safe_pdf_status_only | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_toggle_off_finalization_creates_no_document | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialStatementPdfTest.php::test_toggle_on_finalization_creates_exactly_one_queued_document_and_dispatches_job | a | weekly statement PDF generation and recovery |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_business_timezone_boundary_includes_and_excludes_orders_accurately | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_charged_entries_contribute_and_excluded_or_pending_entries_do_not_contribute_to_weekly | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_current_week_uses_monday_to_monday_business_local_boundaries_with_timezone | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_existing_monthly_overview_fields_remain_present_and_semantically_unchanged | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_pending_payment_claim_does_not_reduce_amount_due_until_verified | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_receivables_only_counts_finalized_outstanding_statements_and_ignores_open | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_receivables_overdue_and_future_due_and_next_due_at | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_valid_adjustment_attached_directly_to_open_weekly_statement_is_included | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_weekly_adjustment_attribution_strictly_includes_charged_and_excludes_non_billable_entry | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_weekly_adjustment_handling_adjusts_estimated_fee_correctly | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_weekly_gross_fee_is_exact_minor_unit_sum | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyBillingSummaryTest.php::test_when_all_outstanding_statements_are_overdue_next_due_at_is_null | a | weekly summary and receivables of the restaurant overview |  |
| Feature/CommercialWeeklyStatementTest.php::test_database_unique_constraint_rejects_a_second_statement_claim | a | weekly statement generation and finalization |  |
| Feature/CommercialWeeklyStatementTest.php::test_manual_finalization_records_the_actual_user_actor | a | weekly statement generation and finalization |  |
| Feature/CommercialWeeklyStatementTest.php::test_overlapping_finalization_fails_clearly_and_finalized_membership_remains_immutable | a | weekly statement generation and finalization |  |
| Feature/CommercialWeeklyStatementTest.php::test_weekly_command_continues_after_one_business_fails_and_returns_failure | a | weekly statement generation and finalization |  |
| Feature/CommercialWeeklyStatementTest.php::test_weekly_command_finalizes_only_the_completed_business_local_week_with_half_open_boundaries_and_is_idempotent | a | weekly statement generation and finalization |  |
| Feature/FreeTrialBillingAndAdminNotificationTest.php::test_a_new_payment_shows_up_straight_away | b | SuperAdmin pending-claim list (now wallet top-ups only); Feature/SuperAdminWalletTopUpNotificationTest.php | Feature/CommercialBillingPaygReadsTest.php::same |
| Feature/FreeTrialBillingAndAdminNotificationTest.php::test_a_payment_leaves_the_list_once_it_has_been_verified_or_rejected | b | SuperAdmin pending-claim list (now wallet top-ups only); Feature/SuperAdminWalletTopUpNotificationTest.php | Feature/CommercialBillingPaygReadsTest.php::same (rejected claims are not pending) |
| Feature/FreeTrialBillingAndAdminNotificationTest.php::test_only_a_superadmin_can_read_the_notifications | b | SuperAdmin pending-claim list (now wallet top-ups only); Feature/SuperAdminWalletTopUpNotificationTest.php | Feature/CommercialBillingPaygReadsTest.php::same (non-SuperAdmin 403) |
| Feature/FreeTrialBillingAndAdminNotificationTest.php::test_the_admin_is_told_about_payments_waiting_for_verification | b | SuperAdmin pending-claim list (now wallet top-ups only); Feature/SuperAdminWalletTopUpNotificationTest.php | Feature/CommercialBillingPaygReadsTest.php::the_superadmin_notification_list_shows_pending_wallet_top_ups_only_capped_at_ten_with_the_real_count |
| Feature/FreeTrialBillingAndAdminNotificationTest.php::test_the_list_shows_at_most_ten_but_the_count_is_the_real_total | b | SuperAdmin pending-claim list (now wallet top-ups only); Feature/SuperAdminWalletTopUpNotificationTest.php | Feature/CommercialBillingPaygReadsTest.php::same (12 pending -> 10 listed, count 12) |
| Feature/PaygConversionAndOverrideTest.php::test_a_price_a_superadmin_sets_for_a_prepaid_restaurant_is_recorded_as_an_override_and_a_weekly_one_is_not | b | SuperAdmin per-restaurant price is a payg_override that global changes never touch (the Turkish Hub case) | PaygConversionAndOverrideTest::a_price_a_superadmin_sets_for_a_restaurant_is_recorded_as_an_override_that_a_global_change_never_touches |
| Feature/PaygConversionAndOverrideTest.php::test_a_price_scheduled_for_later_must_be_settled_before_a_restaurant_can_move | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PaygConversionAndOverrideTest.php::test_a_restaurant_with_no_pricing_cannot_keep_it_but_can_take_the_payg_terms | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PaygConversionAndOverrideTest.php::test_a_special_agreement_can_be_kept_as_an_explicit_override_that_global_changes_never_touch | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PaygConversionAndOverrideTest.php::test_a_weekly_restaurant_with_its_own_percentage_moves_onto_the_payg_terms_and_its_history_is_untouched | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PaygConversionAndOverrideTest.php::test_the_pricing_choice_is_required_and_never_guessed | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PaygCutoverTest.php::test_a_newly_approved_restaurant_is_prepaid_and_an_existing_account_is_never_converted_by_approval | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_payment_claim_cannot_slip_in_beside_a_switch_to_prepaid | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_prepaid_restaurant_cannot_submit_or_verify_a_statement_payment | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_prepaid_restaurants_orders_cannot_enter_weekly_billing | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_settled_weekly_restaurant_moves_once_keeps_its_history_and_it_stays_readable | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_weekly_restaurant_cannot_move_while_anything_is_owed_waiting_or_open | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_weekly_restaurant_cannot_top_up_hold_wallet_funds_or_have_a_top_up_verified | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_a_weekly_restaurant_with_unfinished_orders_or_unposted_adjustments_cannot_move | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_approval_with_the_rollout_on_prices_and_marks_a_restaurant_prepaid_together_from_the_payg_terms | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_both_payment_paths_take_the_same_lock_on_a_reference | b | one bank reference claimed once | covered: Feature/WalletTopUpTest.php::a_payment_reference_or_proof_can_be_claimed_only_once_and_the_refusal_reveals_nothing; PostgresConcurrency/PostgresWalletConcurrencyTest.php::parallel_claims_of_one_payment_reference_by_different_restaurants_create_one_claim |
| Feature/PaygCutoverTest.php::test_prepaid_billing_is_off_by_default_and_while_off_nothing_changes_for_anyone | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_running_out_of_wallet_funds_never_creates_a_postpaid_debt | b | an order the wallet cannot cover is refused; no postpaid debt | covered: Feature/Phase3/CommissionAdmissionRefundTest.php::an_order_the_wallet_cannot_cover_is_refused_alone_and_the_restaurant_stays_open (hold is atomic; PrepaidWalletTest hold/settle/release exact-once) |
| Feature/PaygCutoverTest.php::test_the_billing_mode_row_is_permanent_and_assigning_it_twice_creates_one | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_the_readiness_and_switch_commands_report_and_change_only_what_they_say | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_the_weekly_schedule_bills_only_weekly_restaurants | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygCutoverTest.php::test_weekly_payments_and_prepaid_top_ups_still_work_for_their_own_restaurants | a | weekly-to-PAYG cutover, billing-mode row, readiness/switch commands |  |
| Feature/PaygEffectiveTimeTest.php::test_a_weekly_restaurant_whose_last_order_finished_a_second_ago_can_move_at_once | a | moving a weekly restaurant onto PAYG |  |
| Feature/PaygEffectiveTimeTest.php::test_a_weekly_restaurant_whose_order_just_completed_is_asked_to_try_again_instead_of_getting_a_price_from_the_future | a | moving a weekly restaurant onto PAYG |  |
| Feature/Phase1/BillingBaselineCharacterizationTest.php::test_a_new_restaurant_cannot_be_approved_onto_weekly_billing | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/Phase1/BillingBaselineCharacterizationTest.php::test_legacy_weekly_an_active_paid_subscription_bypasses_trial_expiry | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/Phase1/BillingContractTargetSpecTest.php::test_target_t03_failed_provisioning_leaves_no_half_approved_business | b | failed provisioning leaves nothing half-approved | covered: Feature/Phase2/ApprovalPricingInvariantTest.php::a_pricing_failure_rolls_the_whole_approval_back [registration, direct] |
| Feature/Phase10/PaygLifecycleIntegrationTest.php::test_a_legacy_weekly_restaurant_never_touches_the_wallet_or_the_payg_cohort | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/Phase4/RestaurantContributionTest.php::test_a_weekly_restaurant_with_a_waiver_is_reported_apart_and_excluded_from_contribution | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/Phase6/CanonicalEntitlementsTest.php::test_a_legacy_restaurant_without_a_subscription_is_not_shown_an_invented_active_plan | a | weekly plan semantics and weekly add-on refusal |  |
| Feature/Phase6/CanonicalEntitlementsTest.php::test_a_legacy_subscription_shows_its_stored_amount_not_the_plan_list_price | a | weekly plan semantics and weekly add-on refusal |  |
| Feature/Phase6/CanonicalEntitlementsTest.php::test_a_weekly_restaurant_cannot_buy_an_add_on | a | weekly plan semantics and weekly add-on refusal |  |
| Feature/Phase6/CanonicalEntitlementsTest.php::test_legacy_weekly_restaurants_keep_their_plan_semantics_and_subscription_history | a | weekly plan semantics and weekly add-on refusal |  |
| Feature/Phase7/CommercialAccessLifecycleTest.php::test_legacy_weekly_restaurants_are_not_touched | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/Phase8/BillingSummaryApiTest.php::test_a_weekly_restaurant_gets_no_wallet_and_no_commission_block | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/Phase9/PrepaidAdminReadTest.php::test_a_suspended_restaurants_detail_shows_why_and_a_weekly_restaurant_is_not_reported_as_payg | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PremiumFeatureLockTest.php::test_a_weekly_restaurant_keeps_its_plan_based_entitlements | a | weekly plan-based entitlements |  |
| Feature/PremiumFeatureLockTest.php::test_feature_flags_are_exposed_for_the_workspace_and_for_me | b | workspace and /auth/me agree | PremiumFeatureLockTest::feature_flags_are_exposed_for_the_workspace_and_for_me_and_agree |
| Feature/PremiumFeatureLockTest.php::test_other_tenants_roles_and_weekly_lockouts_are_unchanged | b | tenant and role isolation of premium APIs | PremiumFeatureLockTest::other_tenants_and_lower_roles_stay_locked_out_of_premium_apis (the weekly lock-out half is weekly-only) |
| Feature/PrepaidAccessPolicyTest.php::test_a_weekly_restaurant_never_gets_the_bot_back_after_an_expired_trial_whatever_its_wallet | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PrepaidAccessPolicyTest.php::test_a_weekly_restaurant_with_an_expired_trial_is_still_locked_out | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PrepaidAccessPolicyTest.php::test_qr_and_web_stay_open_for_prepaid_after_expiry_but_not_for_weekly_or_suspended_restaurants | b | storefront open after the trial for PAYG, closed when suspended | PrepaidAccessPolicyTest::qr_and_web_stay_open_after_the_trial_for_a_payg_restaurant_but_not_for_a_suspended_one |
| Feature/PrepaidWalletExposureTest.php::test_a_weekly_restaurants_unbilled_and_unpaid_fees_are_still_exposure_and_can_exceed_the_limit | a | weekly exposure and unbilled weekly debt |  |
| Feature/PrepaidWalletExposureTest.php::test_accrual_reporting_keeps_prepaid_fees_and_wallet_commissions_are_reported_net_and_separately | a | weekly exposure and unbilled weekly debt |  |
| Feature/PrepaidWalletExposureTest.php::test_adjustments_follow_their_entry_wallet_path_ones_are_excluded_weekly_ones_still_count | a | weekly exposure and unbilled weekly debt |  |
| Feature/PrepaidWalletExposureTest.php::test_after_a_switch_to_prepaid_reopened_weekly_debt_counts_and_new_wallet_fees_do_not | a | weekly exposure and unbilled weekly debt |  |
| Feature/PrepaidWalletTest.php::test_a_refunded_wallet_order_is_never_on_a_statement_and_a_prepaid_restaurant_gets_no_statements_at_all | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PrepaidWalletTest.php::test_an_order_already_on_a_weekly_statement_is_never_also_charged_to_the_wallet | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/PricingSupersedeAfterBillingTest.php::test_the_rate_can_be_changed_after_orders_were_billed_and_each_order_keeps_its_own_rate | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/RestaurantTableOrderingTest.php::test_table_ordering_requires_plan_entitlement_for_qr_validation_and_ordering | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/StateConvergenceAndEntitlementTest.php::test_ai_effective_state_requires_both_plan_entitlement_and_active_flag | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/StorefrontTrialExpiredTest.php::test_an_international_number_is_kept_and_a_missing_one_is_null | a | weekly lock-out when the trial ends (PAYG restaurants stay open) |  |
| Feature/StorefrontTrialExpiredTest.php::test_table_qr_ordering_stops_too | a | weekly lock-out when the trial ends (PAYG restaurants stay open) |  |
| Feature/StorefrontTrialExpiredTest.php::test_the_message_carries_the_orderpilot_whatsapp_contact_when_one_is_set | a | weekly lock-out when the trial ends (PAYG restaurants stay open) |  |
| Feature/StorefrontTrialExpiredTest.php::test_the_web_menu_stops_when_the_trial_has_ended | a | weekly lock-out when the trial ends (PAYG restaurants stay open) |  |
| Feature/StorefrontTrialExpiredTest.php::test_web_orders_and_delivery_quotes_stop | a | weekly lock-out when the trial ends (PAYG restaurants stay open) |  |
| Feature/SubscriptionPlanTest.php::test_business_has_feature_resolves_via_active_subscription | a | plan-subscription entitlements and expiry for weekly restaurants (PAYG features are core) |  |
| Feature/SubscriptionPlanTest.php::test_subscription_expiration_command_transitions_grace_period_and_disables_ai | a | plan-subscription entitlements and expiry for weekly restaurants (PAYG features are core) |  |
| Feature/SubscriptionPlanTest.php::test_tenant_can_view_active_subscription | a | plan-subscription entitlements and expiry for weekly restaurants (PAYG features are core) |  |
| Feature/SuperAdminBusiness360ContractTest.php::test_plan_access_contract_with_active_subscription_and_feature_override | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/SuperAdminDirectCreationPrepaidTest.php::test_a_failure_after_the_prices_are_written_is_rolled_back_whole | b | atomic approval | covered: Feature/Phase2/ApprovalPricingInvariantTest.php::a_pricing_failure_rolls_the_whole_approval_back [direct] |
| Feature/SuperAdminDirectCreationPrepaidTest.php::test_a_pending_creation_is_untouched_by_the_prepaid_setup | b | pending direct creation gets no trial or pricing | SuperAdminDirectCreationPrepaidTest::a_pending_direct_creation_gets_no_trial_and_no_pricing_until_it_is_approved |
| Feature/SuperAdminDirectCreationPrepaidTest.php::test_registration_and_approval_still_make_a_prepaid_restaurant_and_existing_restaurants_are_not_touched | b | registration + approval path | covered: Feature/Phase2/ApprovalPricingInvariantTest.php::one_approval_instant_is_recorded_everywhere [registration] |
| Feature/SuperAdminDirectCreationPrepaidTest.php::test_with_the_rollout_off_a_directly_created_active_restaurant_is_refused_and_leaves_nothing_behind | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/SuperAdminDirectCreationPrepaidTest.php::test_with_the_rollout_on_a_directly_created_restaurant_is_prepaid_with_valid_pricing | b | approval = 14-day trial + PAYG pricing, direct path | covered: Feature/Phase2/ApprovalPricingInvariantTest.php::an_approval_never_leaves_an_active_approved_restaurant_without_pricing [direct]; Feature/ApprovalAppliesCommercialPricingTest.php::approval_creates_a_free_trial_price_and_then_the_payg_terms |
| Feature/SuperAdminFeatureReportingTest.php::test_weekly_effective_access_is_unchanged | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/SuperAdminPrepaidWalletOverviewTest.php::test_legacy_weekly_metrics_are_unchanged_by_wallet_activity | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/SuperAdminRestaurantWalletSummaryTest.php::test_a_switched_restaurant_keeps_weekly_history_out_of_wallet_figures | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/SuperAdminRestaurantWalletTest.php::test_legacy_restaurant_reports_legacy_mode | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/SuperAdminTest.php::test_superadmin_can_toggle_business_status_and_ai | b | SuperAdmin AI and status toggle | SuperAdminTest::superadmin_can_toggle_business_ai_and_status (AI toggled first: a suspended PAYG restaurant has no effective AI, so toggle-ai reports the opposite of the stored flag) |
| Feature/SuperAdminTrialVisibilityTest.php::test_existing_login_behavior_remains_403_trial_expired | a | weekly trial-expired lock-out classification |  |
| Feature/SuperAdminTrialVisibilityTest.php::test_paid_subscription_bypass_does_not_classify_as_expired | a | weekly trial-expired lock-out classification |  |
| Feature/SuperAdminWalletTopUpNotificationTest.php::test_a_pending_claim_appears_with_only_safe_fields_and_the_legacy_payments_are_unaffected | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/TrialAndApprovalTest.php::test_a_new_restaurant_is_never_approved_onto_weekly_billing_when_payg_onboarding_is_off | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/TrialExpiredBotTest.php::test_a_paid_active_subscription_keeps_the_bot_on_after_the_trial_date | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/TrialToPaidReconciliationTest.php::test_weekly_restaurants_keep_their_trial_expired_behaviour | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/WalletOrderIntegrationTest.php::test_a_weekly_restaurants_orders_follow_the_original_flow_without_the_wallet | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/WalletTopUpTest.php::test_a_transaction_a_weekly_billed_restaurant_claimed_for_a_statement_cannot_also_fund_a_wallet | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| Feature/WalletTopUpTest.php::test_wallet_top_ups_and_statement_payments_never_mix | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |
| PostgresConcurrency/PostgresCommercialAccountingConcurrencyTest.php::test_concurrent_statement_finalization_and_entry_adjustment_race_preserves_freeze_invariant | a | statement, collection and payment races |  |
| PostgresConcurrency/PostgresCommercialAccountingConcurrencyTest.php::test_different_payments_cannot_concurrently_overconsume_statement_outstanding | a | statement, collection and payment races |  |
| PostgresConcurrency/PostgresCommercialAccountingConcurrencyTest.php::test_overlapping_statements_cannot_concurrently_claim_the_same_order_entry | a | statement, collection and payment races |  |
| PostgresConcurrency/PostgresCommercialAccountingConcurrencyTest.php::test_postgres_payment_search_casts_uuid_safely | a | statement, collection and payment races |  |
| PostgresConcurrency/PostgresCommercialAccountingConcurrencyTest.php::test_same_payment_concurrent_verification_creates_one_effective_allocation | a | statement, collection and payment races |  |
| PostgresConcurrency/PostgresCommercialAccountingConcurrencyTest.php::test_statement_generation_finalization_and_collection_races_are_safe | a | statement, collection and payment races |  |
| PostgresConcurrency/PostgresCommercialBillingConcurrencyTest.php::test_missing_pricing_race_creates_one_pending_entry_and_later_retry_charges_it | b | one pending entry under a race, completed later | PostgresCommercialBillingConcurrencyTest::missing_pricing_race_creates_one_pending_entry_and_later_retry_completes_it |
| PostgresConcurrency/PostgresCommercialBillingConcurrencyTest.php::test_postgres_unique_constraint_and_concurrent_eligible_billing_are_idempotent | b | one billing entry per order under a race | PostgresCommercialBillingConcurrencyTest::postgres_unique_constraint_and_concurrent_billing_of_one_order_are_idempotent (PAYG: free source -> excluded entry); also PostgresCommissionConcurrencyTest::parallel_duplicate_completions_take_the_commission_once |
| PostgresConcurrency/PostgresWalletConcurrencyTest.php::test_a_wallet_top_up_and_a_weekly_payment_cannot_both_claim_one_bank_transaction | b | one bank reference claimed once (the weekly side no longer exists) | covered: PostgresWalletConcurrencyTest::parallel_claims_of_one_payment_reference_by_different_restaurants_create_one_claim |
| PostgresConcurrency/PostgresWalletConcurrencyTest.php::test_a_weekly_payment_and_a_switch_to_prepaid_never_both_succeed | a | weekly statements / weekly payments / reminders / policy / billing-mode switch: behaviour that no longer exists |  |

## Known limitations

- `CommercialOrderBillingService` still contains its non-prepaid branch as dead code; its weekly-path tests were removed with it. Restructuring that commission engine was left out on purpose.
- `toggle-ai` derives the new state from the effective AI state, so for a suspended PAYG restaurant it reports the opposite of the stored flag. Behaviour noted, not changed.
- Inbound WhatsApp messages of a suspended PAYG restaurant are not stored (RolloutRoutingTest was adapted); the weekly behaviour stored them.
