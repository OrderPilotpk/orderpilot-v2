import React, { useState, useEffect } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  AlertTriangle,
  ChevronDown,
  ChevronUp,
  Globe,
  Loader2,
  Lock,
  RefreshCw,
  Shield,
  ShieldAlert,
  ShieldCheck,
} from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Skeleton } from '../../../components/ui/skeleton';
import {
  commercialBillingAdminApi,
  formatAccountLimitMoney,
  parseDecimalToMinor,
  type CommercialAccountLimitPayload,
} from '../api/commercialBillingAdminApi';

// ==========================================
// 1. OVERVIEW COMPACT SUMMARY CARD
// ==========================================
export interface AccountProtectionOverviewCardProps {
  payload?: CommercialAccountLimitPayload;
  isLoading: boolean;
  isError: boolean;
  onRetry: () => void;
}

export function AccountProtectionOverviewCard({
  payload,
  isLoading,
  isError,
  onRetry,
}: AccountProtectionOverviewCardProps) {
  if (isLoading) {
    return (
      <div className="rounded-xl border border-slate-200 bg-white p-5 space-y-3" data-testid="account-protection-overview-loading">
        <div className="flex items-center justify-between">
          <Skeleton className="h-4 w-32" />
          <Skeleton className="h-4 w-20" />
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <Skeleton className="h-16 w-full rounded-lg" />
          <Skeleton className="h-16 w-full rounded-lg" />
          <Skeleton className="h-16 w-full rounded-lg" />
        </div>
      </div>
    );
  }

  if (isError || !payload) {
    return (
      <div className="rounded-xl border border-rose-200 bg-rose-50/50 p-5 text-xs text-rose-700" data-testid="account-protection-overview-error">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <AlertCircle className="h-4 w-4 shrink-0 text-rose-600" />
            <span className="font-semibold">Failed to load Account Protection</span>
          </div>
          <Button variant="outline" size="sm" onClick={onRetry} className="h-7 text-xs border-rose-300 hover:bg-rose-100">
            <RefreshCw className="mr-1.5 h-3 w-3" /> Retry
          </Button>
        </div>
      </div>
    );
  }

  const { configured, account_limit, state, exposure, restriction } = payload;
  const isRestricted = restriction?.is_restricted;

  const stateLabel =
    state === 'not_configured'
      ? 'Not configured'
      : state === 'within_limit'
      ? 'Within limit'
      : 'Limit exceeded';

  const stateBadgeClass =
    state === 'not_configured'
      ? 'border-slate-200 bg-slate-100 text-slate-600'
      : state === 'within_limit'
      ? 'border-emerald-300 bg-emerald-50 text-emerald-700'
      : 'border-amber-300 bg-amber-50 text-amber-800';

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-5 space-y-4" data-testid="account-protection-overview">
      <div className="flex items-center justify-between">
        <div className="flex items-center gap-2">
          <Shield className="h-4 w-4 text-slate-500" />
          <h4 className="text-xs font-bold uppercase tracking-wider text-slate-700">Account Protection</h4>
        </div>
        <div className="flex items-center gap-2">
          {isRestricted && (
            <Badge variant="outline" className="border-rose-300 bg-rose-50 text-rose-700 text-[10px] font-semibold" data-testid="overview-restricted-badge">
              Ordering Restricted
            </Badge>
          )}
          <Badge variant="outline" className={`text-[10px] font-semibold ${stateBadgeClass}`} data-testid="overview-protection-state-badge">
            {stateLabel}
          </Badge>
        </div>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
        <div className="rounded-lg bg-slate-50 p-3">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">Account Limit</span>
          <div className="mt-1 text-base font-bold text-slate-900" data-testid="overview-account-limit">
            {configured && account_limit
              ? formatAccountLimitMoney(account_limit.amount_minor, account_limit.currency)
              : 'Not configured'}
          </div>
        </div>

        <div className="rounded-lg bg-slate-50 p-3">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">Total Balance</span>
          <div className="mt-1 text-base font-bold text-slate-900" data-testid="overview-total-balance">
            {formatAccountLimitMoney(exposure.amount_minor, exposure.currency)}
          </div>
        </div>

        <div className="rounded-lg bg-slate-50 p-3">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">Protection State</span>
          <div className="mt-1 text-base font-bold text-slate-900" data-testid="overview-protection-state">
            {stateLabel}
          </div>
        </div>
      </div>

      {state === 'limit_exceeded' && !isRestricted && (
        <div className="rounded-lg border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-900 flex items-start gap-2" data-testid="overview-limit-exceeded-warning">
          <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600 mt-0.5" />
          <div>
            <p className="font-semibold text-amber-900">Limit exceeded</p>
            <p className="text-amber-800 text-[11px] mt-0.5">
              Financial warning only: total balance exceeds the configured account limit. Ordering remains allowed because manual intake restriction has not been applied.
            </p>
          </div>
        </div>
      )}
    </div>
  );
}

// ==========================================
// 2. SETTINGS ACCOUNT LIMIT SECTION
// ==========================================
export interface AccountProtectionSettingsSectionProps {
  businessId: string;
  businessCurrency?: string;
  payload?: CommercialAccountLimitPayload;
  isLoading: boolean;
  isError: boolean;
  onRetry: () => void;
  onUpdated: () => void;
}

export function AccountProtectionSettingsSection({
  businessId,
  businessCurrency = 'PKR',
  payload,
  isLoading,
  isError,
  onRetry,
  onUpdated,
}: AccountProtectionSettingsSectionProps) {
  const queryClient = useQueryClient();

  const [limitDialogOpen, setLimitDialogOpen] = useState(false);
  const [clearDialogOpen, setClearDialogOpen] = useState(false);
  const [showBreakdown, setShowBreakdown] = useState(false);

  // Form states for Set/Change
  const [limitInput, setLimitInput] = useState('');
  const [reasonInput, setReasonInput] = useState('');
  const [formError, setFormError] = useState<string | null>(null);
  const [mutationErrorMessage, setMutationErrorMessage] = useState<string | null>(null);

  // Form states for Clear
  const [clearReasonInput, setClearReasonInput] = useState('');
  const [clearMutationErrorMessage, setClearMutationErrorMessage] = useState<string | null>(null);

  // Form states for Restrict
  const [restrictDialogOpen, setRestrictDialogOpen] = useState(false);
  const [restrictReasonInput, setRestrictReasonInput] = useState('');
  const [restrictMutationError, setRestrictMutationError] = useState<string | null>(null);

  // Form states for Restore (Unrestrict)
  const [restoreDialogOpen, setRestoreDialogOpen] = useState(false);
  const [restoreReasonInput, setRestoreReasonInput] = useState('');
  const [restoreMutationError, setRestoreMutationError] = useState<string | null>(null);

  // Initialize input when dialog opens
  useEffect(() => {
    if (limitDialogOpen) {
      if (payload?.configured && payload.account_limit) {
        // Pre-fill major units
        const major = payload.account_limit.amount_minor / 100;
        setLimitInput(major.toString());
      } else {
        setLimitInput('');
      }
      setReasonInput('');
      setFormError(null);
      setMutationErrorMessage(null);
    }
  }, [limitDialogOpen, payload]);

  useEffect(() => {
    if (clearDialogOpen) {
      setClearReasonInput('');
      setClearMutationErrorMessage(null);
    }
  }, [clearDialogOpen]);

  useEffect(() => {
    if (restrictDialogOpen) {
      setRestrictReasonInput('');
      setRestrictMutationError(null);
    }
  }, [restrictDialogOpen]);

  useEffect(() => {
    if (restoreDialogOpen) {
      setRestoreReasonInput('');
      setRestoreMutationError(null);
    }
  }, [restoreDialogOpen]);

  // Set / Change mutation
  const setLimitMutation = useMutation({
    mutationFn: async (vars: { account_limit_minor: number; reason: string }) => {
      return commercialBillingAdminApi.updateAccountLimit(businessId, vars);
    },
    onSuccess: () => {
      toast.success('Account Limit updated');
      setLimitDialogOpen(false);
      onUpdated();
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-account-limit', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-business', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
    },
    onError: (err: unknown) => {
      const msg = err instanceof Error ? err.message : 'Failed to update Account Limit';
      setMutationErrorMessage(msg);
    },
  });

  // Clear mutation
  const clearLimitMutation = useMutation({
    mutationFn: async (vars: { reason: string }) => {
      return commercialBillingAdminApi.updateAccountLimit(businessId, {
        account_limit_minor: null,
        reason: vars.reason,
      });
    },
    onSuccess: () => {
      toast.success('Account Limit updated');
      setClearDialogOpen(false);
      onUpdated();
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-account-limit', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-business', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
    },
    onError: (err: unknown) => {
      const msg = err instanceof Error ? err.message : 'Failed to remove Account Limit';
      setClearMutationErrorMessage(msg);
    },
  });

  // Restrict mutation
  const restrictMutation = useMutation({
    mutationFn: async (vars: { reason: string }) => {
      return commercialBillingAdminApi.updateRestriction(businessId, {
        restricted: true,
        reason: vars.reason,
      });
    },
    onSuccess: (data) => {
      toast.success('New online orders restricted');
      setRestrictDialogOpen(false);
      if (data) {
        queryClient.setQueryData(['admin-commercial-account-limit', businessId], data);
      }
      onUpdated();
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-account-limit', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-business', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
    },
    onError: (err: unknown) => {
      const msg = err instanceof Error ? err.message : 'Failed to restrict new online orders';
      setRestrictMutationError(msg);
      // Hardening: refetch Account Limit so UI catches up with current backend state
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-account-limit', businessId] });
    },
  });

  // Restore (Unrestrict) mutation
  const restoreMutation = useMutation({
    mutationFn: async (vars: { reason: string }) => {
      return commercialBillingAdminApi.updateRestriction(businessId, {
        restricted: false,
        reason: vars.reason,
      });
    },
    onSuccess: (data) => {
      toast.success('New online orders restored');
      setRestoreDialogOpen(false);
      if (data) {
        queryClient.setQueryData(['admin-commercial-account-limit', businessId], data);
      }
      onUpdated();
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-account-limit', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-business', businessId] });
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
    },
    onError: (err: unknown) => {
      const msg = err instanceof Error ? err.message : 'Failed to restore new online orders';
      setRestoreMutationError(msg);
      // Hardening: refetch Account Limit so UI catches up with current backend state
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-account-limit', businessId] });
    },
  });

  const handleLimitSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setMutationErrorMessage(null);

    const trimmedLimit = limitInput.trim();
    if (!trimmedLimit) {
      setFormError('Account limit is required.');
      return;
    }

    const minor = parseDecimalToMinor(trimmedLimit);
    if (minor === null || minor <= 0) {
      setFormError('Account limit must be a positive number greater than 0 with at most 2 decimal places.');
      return;
    }

    const trimmedReason = reasonInput.trim();
    if (!trimmedReason || trimmedReason.length < 1 || trimmedReason.length > 500) {
      setFormError('Reason is required and must be between 1 and 500 characters.');
      return;
    }

    setFormError(null);
    setLimitMutation.mutate({
      account_limit_minor: minor,
      reason: trimmedReason,
    });
  };

  const handleClearSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setClearMutationErrorMessage(null);

    const trimmedReason = clearReasonInput.trim();
    if (!trimmedReason || trimmedReason.length < 1 || trimmedReason.length > 500) {
      setClearMutationErrorMessage('Reason is required and must be between 1 and 500 characters.');
      return;
    }

    clearLimitMutation.mutate({ reason: trimmedReason });
  };

  const handleRestrictSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setRestrictMutationError(null);

    const trimmedReason = restrictReasonInput.trim();
    if (!trimmedReason || trimmedReason.length < 1 || trimmedReason.length > 500) {
      setRestrictMutationError('Reason is required and must be between 1 and 500 characters.');
      return;
    }

    restrictMutation.mutate({ reason: trimmedReason });
  };

  const handleRestoreSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setRestoreMutationError(null);

    const trimmedReason = restoreReasonInput.trim();
    if (!trimmedReason || trimmedReason.length < 1 || trimmedReason.length > 500) {
      setRestoreMutationError('Reason is required and must be between 1 and 500 characters.');
      return;
    }

    restoreMutation.mutate({ reason: trimmedReason });
  };

  if (isLoading) {
    return (
      <div className="rounded-xl border border-slate-200 bg-white p-5 space-y-4" data-testid="account-protection-settings-loading">
        <Skeleton className="h-5 w-64" />
        <Skeleton className="h-4 w-96" />
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 mt-4">
          <Skeleton className="h-20 w-full rounded-lg" />
          <Skeleton className="h-20 w-full rounded-lg" />
          <Skeleton className="h-20 w-full rounded-lg" />
          <Skeleton className="h-20 w-full rounded-lg" />
        </div>
      </div>
    );
  }

  if (isError || !payload) {
    return (
      <div className="rounded-xl border border-rose-200 bg-rose-50/50 p-5 text-rose-700" data-testid="account-protection-settings-error">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <AlertCircle className="h-5 w-5 text-rose-600" />
            <div>
              <p className="font-semibold text-sm">Failed to load Account Protection</p>
              <p className="text-xs text-rose-600 mt-0.5">Could not retrieve account limit and exposure data.</p>
            </div>
          </div>
          <Button variant="outline" size="sm" onClick={onRetry} className="border-rose-300 hover:bg-rose-100">
            <RefreshCw className="mr-2 h-3.5 w-3.5" /> Retry
          </Button>
        </div>
      </div>
    );
  }

  const { configured, account_limit, state, exposure, breakdown, remaining_headroom_minor, over_limit_minor, other_currency_exposure, restriction } = payload;
  const isRestricted = restriction?.is_restricted;
  const limitCurrency = configured && account_limit ? account_limit.currency : businessCurrency;

  const stateLabel =
    state === 'not_configured'
      ? 'Not configured'
      : state === 'within_limit'
      ? 'Within limit'
      : 'Limit exceeded';

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-5 space-y-5" data-testid="account-protection-settings">
      {/* Section Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-b border-slate-100 pb-4">
        <div>
          <h4 className="text-sm font-semibold text-slate-900">Account Limit & Collection Protection</h4>
          <p className="text-xs text-slate-500 mt-0.5">
            Configure financial exposure thresholds and monitor collection risk independently from billing status.
          </p>
        </div>
        <div className="flex items-center gap-2">
          {!configured ? (
            <Button
              type="button"
              size="sm"
              onClick={() => setLimitDialogOpen(true)}
              className="text-xs font-medium"
              data-testid="set-account-limit-button"
            >
              Set Account Limit
            </Button>
          ) : (
            <>
              <Button
                type="button"
                size="sm"
                variant="outline"
                onClick={() => setClearDialogOpen(true)}
                className="text-xs font-medium border-rose-200 text-rose-700 hover:bg-rose-50 hover:text-rose-800"
                data-testid="remove-account-limit-button"
              >
                Remove Account Limit
              </Button>
              <Button
                type="button"
                size="sm"
                onClick={() => setLimitDialogOpen(true)}
                className="text-xs font-medium"
                data-testid="change-account-limit-button"
              >
                Change Account Limit
              </Button>
            </>
          )}
        </div>
      </div>

      {/* Prominent Read-State Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
        <div className="rounded-lg bg-slate-50 p-3.5 border border-slate-100">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">Account Limit</span>
          <div className="mt-1.5 text-base font-bold text-slate-900" data-testid="settings-account-limit">
            {configured && account_limit
              ? formatAccountLimitMoney(account_limit.amount_minor, account_limit.currency)
              : 'Not configured'}
          </div>
        </div>

        <div className="rounded-lg bg-slate-50 p-3.5 border border-slate-100">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">Total Balance</span>
          <div className="mt-1.5 text-base font-bold text-slate-900" data-testid="settings-total-balance">
            {formatAccountLimitMoney(exposure.amount_minor, exposure.currency)}
          </div>
        </div>

        <div className="rounded-lg bg-slate-50 p-3.5 border border-slate-100">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">
            {configured && state === 'limit_exceeded' ? 'Amount Over Limit' : 'Remaining Allowance'}
          </span>
          <div
            className={`mt-1.5 text-base font-bold ${configured && state === 'limit_exceeded' ? 'text-amber-700' : 'text-slate-900'}`}
            data-testid="settings-allowance-or-overage"
          >
            {configured
              ? state === 'within_limit'
                ? formatAccountLimitMoney(remaining_headroom_minor, account_limit?.currency)
                : formatAccountLimitMoney(over_limit_minor, account_limit?.currency)
              : '—'}
          </div>
        </div>

        <div className="rounded-lg bg-slate-50 p-3.5 border border-slate-100">
          <span className="text-slate-500 uppercase tracking-wider font-medium text-[10px]">Protection State</span>
          <div className="mt-1.5 text-base font-bold text-slate-900" data-testid="settings-protection-state">
            {stateLabel}
          </div>
        </div>
      </div>

      {/* Semantic Warning: Limit exceeded is NOT automatic restriction */}
      {state === 'limit_exceeded' && !isRestricted && (
        <div className="rounded-lg border border-amber-200 bg-amber-50/70 p-3.5 text-xs text-amber-900 flex items-start gap-2.5" data-testid="settings-limit-exceeded-notice">
          <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600 mt-0.5" />
          <div>
            <p className="font-semibold text-amber-900">Financial State: Limit exceeded · Ordering: Allowed</p>
            <p className="text-amber-800 text-[11px] mt-0.5">
              The balance for this restaurant exceeds its configured account limit. This is a financial warning only; new online orders remain allowed until manual restriction is applied.
            </p>
          </div>
        </div>
      )}

      {/* Managed Intake Protection Section (Actionable) */}
      <div className="rounded-lg border border-slate-200 bg-slate-50/50 p-4 text-xs space-y-3" data-testid="settings-restriction-summary">
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
          <div className="flex items-center gap-2">
            <Lock className="h-4 w-4 text-slate-500" />
            <span className="font-semibold text-slate-700">Managed Intake Protection</span>
          </div>
          <div className="flex items-center gap-2">
            {isRestricted ? (
              <>
                <Badge variant="outline" className="border-rose-300 bg-rose-50 text-rose-700 text-[10px] font-semibold" data-testid="restriction-status-badge">
                  New online orders restricted
                </Badge>
                <Badge variant="outline" className="border-amber-300 bg-amber-50 text-amber-800 text-[10px] font-semibold" data-testid="manual-restriction-badge">
                  Manual restriction active
                </Badge>
              </>
            ) : (
              <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px] font-semibold" data-testid="restriction-status-badge">
                New online orders allowed
              </Badge>
            )}
          </div>
        </div>

        {/* Restricted State Details & Notices */}
        {isRestricted ? (
          <div className="space-y-3">
            <div className="text-slate-600 space-y-1 bg-white p-3 rounded-lg border border-slate-200">
              {restriction.restricted_at && (
                <p>
                  <span className="font-medium text-slate-700">Restricted at:</span>{' '}
                  {new Date(restriction.restricted_at).toLocaleString()}
                </p>
              )}
              {restriction.reason && (
                <p>
                  <span className="font-medium text-slate-700">Reason:</span> {restriction.reason}
                </p>
              )}
            </div>

            {state === 'within_limit' && (
              <div className="rounded-lg border border-blue-200 bg-blue-50/70 p-3 text-xs text-blue-900 flex items-start gap-2" data-testid="restricted-within-limit-notice">
                <AlertCircle className="h-4 w-4 shrink-0 text-blue-600 mt-0.5" />
                <p>
                  Balance is now within the Account Limit, but ordering remains restricted until you restore it manually.
                </p>
              </div>
            )}

            {state === 'limit_exceeded' && (
              <div className="rounded-lg border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-900 flex items-start gap-2" data-testid="restricted-limit-exceeded-notice">
                <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600 mt-0.5" />
                <p>
                  The Account Limit is still exceeded. Restoring ordering does not change the outstanding balance or financial warning.
                </p>
              </div>
            )}

            <div className="pt-1 flex justify-end">
              <Button
                type="button"
                size="sm"
                variant="outline"
                onClick={() => setRestoreDialogOpen(true)}
                className="text-xs font-medium border-emerald-300 text-emerald-700 hover:bg-emerald-50 hover:text-emerald-800"
                data-testid="restore-orders-button"
              >
                Restore New Online Orders
              </Button>
            </div>
          </div>
        ) : (
          /* Unrestricted State Details & Actions */
          <div className="space-y-2">
            {!configured ? (
              <p className="text-slate-500 text-[11px]" data-testid="restriction-not-configured-notice">
                Configure an Account Limit before restriction can be applied.
              </p>
            ) : state === 'within_limit' ? (
              <p className="text-slate-500 text-[11px]" data-testid="restriction-within-limit-notice">
                Restriction becomes available only when the Account Limit is exceeded.
              </p>
            ) : (
              /* state === 'limit_exceeded' */
              <div className="pt-1 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <p className="text-amber-800 text-[11px]" data-testid="restriction-limit-exceeded-notice">
                  Financial limit exceeded. You may manually restrict online ordering to prevent further balance accumulation.
                </p>
                <Button
                  type="button"
                  size="sm"
                  variant="destructive"
                  onClick={() => setRestrictDialogOpen(true)}
                  className="text-xs font-medium shrink-0"
                  data-testid="restrict-orders-button"
                >
                  Restrict New Online Orders
                </Button>
              </div>
            )}
          </div>
        )}
      </div>

      {/* Exposure Breakdown (Expandable) */}
      <div className="rounded-lg border border-slate-200 overflow-hidden text-xs">
        <button
          type="button"
          onClick={() => setShowBreakdown((prev) => !prev)}
          className="w-full flex items-center justify-between p-3.5 bg-slate-50 hover:bg-slate-100/70 transition-colors text-left"
          data-testid="toggle-exposure-breakdown"
        >
          <span className="font-semibold text-slate-700">Exposure Breakdown</span>
          <div className="flex items-center gap-1 text-slate-500">
            <span className="text-[11px]">{showBreakdown ? 'Hide details' : 'Show details'}</span>
            {showBreakdown ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
          </div>
        </button>

        {showBreakdown && (
          <div className="p-4 space-y-2.5 bg-white border-t border-slate-200" data-testid="exposure-breakdown-details">
            <div className="flex justify-between border-b border-slate-100 pb-1.5">
              <span className="text-slate-600">Finalized Bills Due:</span>
              <span className="font-mono font-medium text-slate-900" data-testid="breakdown-finalized-due">
                {formatAccountLimitMoney(breakdown.finalized_outstanding_minor, exposure.currency)}
              </span>
            </div>
            <div className="flex justify-between border-b border-slate-100 pb-1.5">
              <span className="text-slate-600">Current Unbilled Fees:</span>
              <span className="font-mono font-medium text-slate-900" data-testid="breakdown-unbilled-fees">
                {formatAccountLimitMoney(breakdown.unbilled_fee_minor, exposure.currency)}
              </span>
            </div>
            <div className="flex justify-between border-b border-slate-100 pb-1.5">
              <span className="text-slate-600">Unbilled Corrections:</span>
              <span className="font-mono font-medium text-slate-900" data-testid="breakdown-unbilled-adjustments">
                {formatAccountLimitMoney(breakdown.unbilled_adjustments_minor, exposure.currency)}
              </span>
            </div>
            <div className="flex justify-between pt-1 font-semibold">
              <span className="text-slate-700">Current Unbilled Total:</span>
              <span className="font-mono text-slate-900" data-testid="breakdown-unbilled-accrued">
                {formatAccountLimitMoney(breakdown.unbilled_accrued_minor, exposure.currency)}
              </span>
            </div>
          </div>
        )}
      </div>

      {/* Multi-Currency Balances (Isolated, never summed) */}
      {other_currency_exposure && other_currency_exposure.length > 0 && (
        <div className="rounded-lg border border-blue-200 bg-blue-50/50 p-4 text-xs space-y-3" data-testid="other-currency-exposure-section">
          <div className="flex items-center gap-2 text-blue-900 font-semibold">
            <Globe className="h-4 w-4 text-blue-600" />
            <span>Other Currency Balances</span>
          </div>
          <p className="text-[11px] text-blue-800">
            These balances are ledgered in separate currencies and are tracked independently. They must not be summed into the primary Total Balance.
          </p>
          <div className="divide-y divide-blue-200/60 bg-white rounded-lg border border-blue-100 p-3">
            {other_currency_exposure.map((other) => (
              <div key={other.currency} className="flex items-center justify-between py-2 first:pt-0 last:pb-0">
                <span className="font-semibold text-slate-800">{other.currency}</span>
                <span className="font-mono font-bold text-slate-900" data-testid={`other-currency-${other.currency}`}>
                  {formatAccountLimitMoney(other.amount_minor, other.currency)}
                </span>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Dialog: Set / Change Account Limit */}
      <Dialog open={limitDialogOpen} onOpenChange={setLimitDialogOpen}>
        <DialogContent className="max-w-md">
          <form onSubmit={handleLimitSubmit}>
            <DialogHeader>
              <DialogTitle>
                {configured ? 'Change Account Limit' : 'Set Account Limit'}
              </DialogTitle>
              <DialogDescription>
                {configured
                  ? 'Update the financial exposure threshold for this restaurant.'
                  : 'Establish a financial exposure threshold for this restaurant.'}
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-3 text-xs">
              {/* Currency Info */}
              <div className="rounded-lg bg-slate-50 p-3 border border-slate-200 text-slate-700">
                {configured ? (
                  <p>
                    <span className="font-semibold text-slate-900">Configured Currency:</span> {account_limit?.currency}{' '}
                    <span className="text-slate-500">(Read-only snapshot)</span>
                  </p>
                ) : (
                  <p className="text-slate-600">
                    This limit will use the restaurant's current billing currency{' '}
                    <span className="font-semibold text-slate-900">({limitCurrency})</span>.
                  </p>
                )}
              </div>

              {/* Major units input */}
              <div>
                <label className="font-semibold text-slate-700 block mb-1">
                  Account Limit ({limitCurrency}) <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  value={limitInput}
                  onChange={(e) => {
                    setLimitInput(e.target.value);
                    if (formError) setFormError(null);
                  }}
                  placeholder="e.g. 60000"
                  className="text-xs"
                  data-testid="account-limit-input"
                />
                <p className="text-[11px] text-slate-500 mt-1">
                  Enter major currency amount (e.g. 60000 = {limitCurrency} 60,000.00). Must be greater than 0 with at most 2 decimals.
                </p>
              </div>

              {/* Reason input */}
              <div>
                <label className="font-semibold text-slate-700 block mb-1">
                  Reason for update <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  value={reasonInput}
                  onChange={(e) => {
                    setReasonInput(e.target.value);
                    if (formError) setFormError(null);
                  }}
                  placeholder="Operational justification for audit log (1–500 chars)..."
                  className="text-xs"
                  maxLength={500}
                  data-testid="account-limit-reason-input"
                />
              </div>

              {formError && (
                <div className="rounded-md border border-rose-200 bg-rose-50 p-2.5 text-xs text-rose-700 flex items-center gap-1.5" data-testid="account-limit-form-error">
                  <AlertCircle className="h-4 w-4 shrink-0" />
                  <span>{formError}</span>
                </div>
              )}

              {mutationErrorMessage && (
                <div className="rounded-md border border-rose-200 bg-rose-50 p-2.5 text-xs text-rose-700 flex items-center gap-1.5" data-testid="account-limit-mutation-error">
                  <AlertCircle className="h-4 w-4 shrink-0" />
                  <span>{mutationErrorMessage}</span>
                </div>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setLimitDialogOpen(false)}
                disabled={setLimitMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                size="sm"
                disabled={setLimitMutation.isPending || !limitInput.trim() || !reasonInput.trim()}
                data-testid="submit-account-limit-button"
              >
                {setLimitMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
                {configured ? 'Update Limit' : 'Set Limit'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Dialog: Remove Account Limit */}
      <Dialog open={clearDialogOpen} onOpenChange={setClearDialogOpen}>
        <DialogContent className="max-w-md">
          <form onSubmit={handleClearSubmit}>
            <DialogHeader>
              <DialogTitle className="text-rose-700 flex items-center gap-2">
                <AlertTriangle className="h-5 w-5 text-rose-600" />
                Remove Account Limit
              </DialogTitle>
              <DialogDescription>
                Removing the Account Limit stops limit comparison for this restaurant. It does not remove outstanding balances.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-3 text-xs">
              {/* Restricted warning if applicable */}
              {isRestricted && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900 flex items-start gap-2" data-testid="clear-restricted-warning">
                  <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600 mt-0.5" />
                  <div>
                    <p className="font-semibold text-amber-900">Restaurant is Manually Restricted</p>
                    <p className="text-amber-800 text-[11px] mt-0.5">
                      This restaurant is currently manually restricted. Removing the Account Limit does not restore new online orders. Restriction must be removed separately.
                    </p>
                  </div>
                </div>
              )}

              <div>
                <label className="font-semibold text-slate-700 block mb-1">
                  Reason for removing limit <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  value={clearReasonInput}
                  onChange={(e) => setClearReasonInput(e.target.value)}
                  placeholder="Operational reason for audit log (1–500 chars)..."
                  className="text-xs"
                  maxLength={500}
                  data-testid="remove-account-limit-reason-input"
                />
              </div>

              {clearMutationErrorMessage && (
                <div className="rounded-md border border-rose-200 bg-rose-50 p-2.5 text-xs text-rose-700 flex items-center gap-1.5" data-testid="remove-account-limit-mutation-error">
                  <AlertCircle className="h-4 w-4 shrink-0" />
                  <span>{clearMutationErrorMessage}</span>
                </div>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setClearDialogOpen(false)}
                disabled={clearLimitMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                variant="destructive"
                size="sm"
                disabled={clearLimitMutation.isPending || !clearReasonInput.trim()}
                data-testid="confirm-remove-account-limit-button"
              >
                {clearLimitMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
                Remove Limit
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Dialog: Restrict New Online Orders */}
      <Dialog open={restrictDialogOpen} onOpenChange={setRestrictDialogOpen}>
        <DialogContent className="max-w-md">
          <form onSubmit={handleRestrictSubmit}>
            <DialogHeader>
              <DialogTitle className="text-rose-700 flex items-center gap-2">
                <AlertTriangle className="h-5 w-5 text-rose-600" />
                Restrict New Online Orders
              </DialogTitle>
              <DialogDescription>
                This manually stops new OrderPilot-managed online ordering for this restaurant.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-3 text-xs">
              <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900 space-y-2">
                <p className="font-semibold text-amber-900">Affected managed online ordering:</p>
                <ul className="list-disc list-inside space-y-1 text-amber-800 text-[11px]">
                  <li>WhatsApp AI</li>
                  <li>Table QR</li>
                  <li>Web / Storefront</li>
                </ul>
              </div>

              <div className="rounded-lg bg-slate-50 p-3 border border-slate-200 text-slate-700 text-[11px] leading-relaxed">
                Existing orders, weekly bills, payments, proofs and Finance access remain available. This action blocks only new managed online order intake.
              </div>

              <div>
                <label className="font-semibold text-slate-700 block mb-1">
                  Reason for restriction <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  value={restrictReasonInput}
                  onChange={(e) => {
                    setRestrictReasonInput(e.target.value);
                    if (restrictMutationError) setRestrictMutationError(null);
                  }}
                  placeholder="Operational reason for audit log (1–500 chars)..."
                  className="text-xs"
                  maxLength={500}
                  data-testid="restrict-reason-input"
                />
              </div>

              {restrictMutationError && (
                <div className="rounded-md border border-rose-200 bg-rose-50 p-2.5 text-xs text-rose-700 flex items-center gap-1.5" data-testid="restrict-mutation-error">
                  <AlertCircle className="h-4 w-4 shrink-0" />
                  <span>{restrictMutationError}</span>
                </div>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setRestrictDialogOpen(false)}
                disabled={restrictMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                variant="destructive"
                size="sm"
                disabled={restrictMutation.isPending || !restrictReasonInput.trim()}
                data-testid="confirm-restrict-button"
              >
                {restrictMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
                Restrict New Online Orders
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      {/* Dialog: Restore New Online Orders */}
      <Dialog open={restoreDialogOpen} onOpenChange={setRestoreDialogOpen}>
        <DialogContent className="max-w-md">
          <form onSubmit={handleRestoreSubmit}>
            <DialogHeader>
              <DialogTitle className="text-emerald-700 flex items-center gap-2">
                <ShieldCheck className="h-5 w-5 text-emerald-600" />
                Restore New Online Orders
              </DialogTitle>
              <DialogDescription>
                This manually restores new OrderPilot-managed online order intake.
              </DialogDescription>
            </DialogHeader>

            <div className="space-y-4 py-3 text-xs">
              {state === 'limit_exceeded' && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900 flex items-start gap-2" data-testid="restore-limit-exceeded-warning">
                  <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600 mt-0.5" />
                  <div>
                    <p className="font-semibold text-amber-900">Limit Still Exceeded</p>
                    <p className="text-amber-800 text-[11px] mt-0.5">
                      The Account Limit is still exceeded. Restoring ordering does not change the outstanding balance or financial warning.
                    </p>
                  </div>
                </div>
              )}

              <div className="rounded-lg bg-slate-50 p-3 border border-slate-200 text-slate-700 text-[11px] leading-relaxed">
                This manually restores new OrderPilot-managed online order intake across WhatsApp AI, Table QR, and Web / Storefront.
              </div>

              <div>
                <label className="font-semibold text-slate-700 block mb-1">
                  Reason for restoring ordering <span className="text-rose-500">*</span>
                </label>
                <Input
                  type="text"
                  value={restoreReasonInput}
                  onChange={(e) => {
                    setRestoreReasonInput(e.target.value);
                    if (restoreMutationError) setRestoreMutationError(null);
                  }}
                  placeholder="Operational reason for audit log (1–500 chars)..."
                  className="text-xs"
                  maxLength={500}
                  data-testid="restore-reason-input"
                />
              </div>

              {restoreMutationError && (
                <div className="rounded-md border border-rose-200 bg-rose-50 p-2.5 text-xs text-rose-700 flex items-center gap-1.5" data-testid="restore-mutation-error">
                  <AlertCircle className="h-4 w-4 shrink-0" />
                  <span>{restoreMutationError}</span>
                </div>
              )}
            </div>

            <DialogFooter>
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setRestoreDialogOpen(false)}
                disabled={restoreMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                type="submit"
                size="sm"
                className="bg-emerald-600 hover:bg-emerald-700 text-white"
                disabled={restoreMutation.isPending || !restoreReasonInput.trim()}
                data-testid="confirm-restore-button"
              >
                {restoreMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
                Restore New Online Orders
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  );
}
