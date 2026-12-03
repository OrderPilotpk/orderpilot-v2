import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  Building2,
  CheckCircle2,
  Edit2,
  Landmark,
  Plus,
  Power,
  RefreshCw,
  Smartphone,
  Wallet,
  Zap,
} from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';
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
import { Switch } from '../../../components/ui/switch';
import {
  commercialBillingAdminApi,
  type CommercialReceivingAccount,
  type CommercialReceivingAccountMethod,
  type CreateReceivingAccountPayload,
  type UpdateReceivingAccountPayload,
} from '../api/commercialBillingAdminApi';

const METHOD_OPTIONS: Array<{
  id: CommercialReceivingAccountMethod;
  label: string;
  description: string;
  icon: typeof Landmark;
}> = [
  { id: 'bank_transfer', label: 'Bank Transfer', description: 'Direct bank account or IBAN settlement', icon: Landmark },
  { id: 'raast', label: 'Raast', description: 'Instant P2P / P2M settlement via Raast ID', icon: Zap },
  { id: 'easypaisa', label: 'Easypaisa', description: 'Telenor Microfinance Bank digital wallet', icon: Smartphone },
  { id: 'jazzcash', label: 'JazzCash', description: 'Mobilink Microfinance Bank digital wallet', icon: Smartphone },
];

function getMethodLabel(method: CommercialReceivingAccountMethod): string {
  switch (method) {
    case 'bank_transfer':
      return 'Bank Transfer';
    case 'raast':
      return 'Raast';
    case 'easypaisa':
      return 'Easypaisa';
    case 'jazzcash':
      return 'JazzCash';
    default:
      return method;
  }
}

function getMethodIcon(method: CommercialReceivingAccountMethod) {
  switch (method) {
    case 'bank_transfer':
      return Landmark;
    case 'raast':
      return Zap;
    case 'easypaisa':
    case 'jazzcash':
      return Smartphone;
    default:
      return Wallet;
  }
}

interface FormState {
  method: CommercialReceivingAccountMethod;
  label: string;
  provider_name: string;
  account_title: string;
  account_number: string;
  iban: string;
  raast_id: string;
  instructions: string;
  display_order: number;
  is_active: boolean;
  reason: string;
}

const initialFormState: FormState = {
  method: 'bank_transfer',
  label: '',
  provider_name: '',
  account_title: '',
  account_number: '',
  iban: '',
  raast_id: '',
  instructions: '',
  display_order: 0,
  is_active: true,
  reason: '',
};

export function ReceivingAccountsSection() {
  const queryClient = useQueryClient();

  const [isAddOpen, setIsAddOpen] = useState(false);
  const [editingAccount, setEditingAccount] = useState<CommercialReceivingAccount | null>(null);
  const [statusTargetAccount, setStatusTargetAccount] = useState<CommercialReceivingAccount | null>(null);
  const [statusReason, setStatusReason] = useState('');

  const [formState, setFormState] = useState<FormState>(initialFormState);

  const accountsQuery = useQuery({
    queryKey: ['commercial-setup-receiving-accounts'],
    queryFn: () => commercialBillingAdminApi.receivingAccounts(),
  });

  const invalidateQueriesAfterChange = () => {
    queryClient.invalidateQueries({ queryKey: ['commercial-setup-receiving-accounts'] });
    queryClient.invalidateQueries({ queryKey: ['commercial-setup-audit'] });
  };

  const createMutation = useMutation({
    mutationFn: (payload: CreateReceivingAccountPayload) =>
      commercialBillingAdminApi.createReceivingAccount(payload),
    onSuccess: () => {
      toast.success('Receiving account added');
      setIsAddOpen(false);
      setFormState(initialFormState);
      invalidateQueriesAfterChange();
    },
    onError: (err: Error) => {
      toast.error(err.message || 'Failed to add receiving account');
    },
  });

  const updateMutation = useMutation({
    mutationFn: ({ id, payload }: { id: string; payload: UpdateReceivingAccountPayload }) =>
      commercialBillingAdminApi.updateReceivingAccount(id, payload),
    onSuccess: () => {
      toast.success('Receiving account updated');
      setEditingAccount(null);
      setFormState(initialFormState);
      invalidateQueriesAfterChange();
    },
    onError: (err: Error) => {
      toast.error(err.message || 'Failed to update receiving account');
    },
  });

  const toggleStatusMutation = useMutation({
    mutationFn: ({ id, isActive, reason }: { id: string; isActive: boolean; reason: string }) =>
      commercialBillingAdminApi.updateReceivingAccount(id, { is_active: isActive, reason }),
    onSuccess: (_, variables) => {
      toast.success(variables.isActive ? 'Receiving account enabled' : 'Receiving account disabled');
      setStatusTargetAccount(null);
      setStatusReason('');
      invalidateQueriesAfterChange();
    },
    onError: (err: Error) => {
      toast.error(err.message || 'Failed to change account status');
    },
  });

  const handleOpenAdd = () => {
    setFormState(initialFormState);
    setIsAddOpen(true);
  };

  const handleOpenEdit = (account: CommercialReceivingAccount) => {
    setEditingAccount(account);
    setFormState({
      method: account.method,
      label: account.label,
      provider_name: account.provider_name ?? '',
      account_title: account.account_title,
      account_number: account.account_number ?? '',
      iban: account.iban ?? '',
      raast_id: account.raast_id ?? '',
      instructions: account.instructions ?? '',
      display_order: account.display_order ?? 0,
      is_active: account.is_active,
      reason: '',
    });
  };

  const handleMethodChange = (newMethod: CommercialReceivingAccountMethod) => {
    setFormState((prev) => {
      if (prev.method === newMethod) {
        return prev;
      }
      // Method change cleanup: clear all destination-specific identity fields
      return {
        ...prev,
        method: newMethod,
        provider_name: '',
        account_number: '',
        iban: '',
        raast_id: '',
      };
    });
  };

  const computeEditChanges = (account: CommercialReceivingAccount, form: FormState) => {
    const methodChanged = form.method !== account.method;
    const labelChanged = form.label.trim() !== account.label;
    const titleChanged = form.account_title.trim() !== account.account_title;
    const instructionsChanged = (form.instructions.trim() || null) !== (account.instructions ?? null);
    const orderChanged = Number(form.display_order) !== (account.display_order ?? 0);

    let destinationChanged = false;
    if (!methodChanged) {
      const providerChanged = (form.provider_name.trim() || null) !== (account.provider_name ?? null);
      const numberChanged = (form.account_number.trim() || null) !== (account.account_number ?? null);
      const ibanChanged = (form.iban.trim() || null) !== (account.iban ?? null);
      const raastChanged = (form.raast_id.trim() || null) !== (account.raast_id ?? null);
      destinationChanged = providerChanged || numberChanged || ibanChanged || raastChanged;
    }

    const isDirty = methodChanged || labelChanged || titleChanged || instructionsChanged || orderChanged || destinationChanged;

    const payload: UpdateReceivingAccountPayload = {
      reason: form.reason.trim(),
    };

    if (methodChanged) {
      payload.method = form.method;
      if (form.method === 'bank_transfer') {
        payload.provider_name = form.provider_name.trim() || null;
        payload.account_number = form.account_number.trim() || null;
        payload.iban = form.iban.trim() || null;
        payload.raast_id = null;
      } else if (form.method === 'raast') {
        payload.provider_name = null;
        payload.account_number = null;
        payload.iban = null;
        payload.raast_id = form.raast_id.trim() || null;
      } else if (form.method === 'easypaisa' || form.method === 'jazzcash') {
        payload.provider_name = form.provider_name.trim() || null;
        payload.account_number = form.account_number.trim() || null;
        payload.iban = null;
        payload.raast_id = null;
      }
    } else {
      if ((form.provider_name.trim() || null) !== (account.provider_name ?? null)) {
        payload.provider_name = form.provider_name.trim() || null;
      }
      if ((form.account_number.trim() || null) !== (account.account_number ?? null)) {
        payload.account_number = form.account_number.trim() || null;
      }
      if ((form.iban.trim() || null) !== (account.iban ?? null)) {
        payload.iban = form.iban.trim() || null;
      }
      if ((form.raast_id.trim() || null) !== (account.raast_id ?? null)) {
        payload.raast_id = form.raast_id.trim() || null;
      }
    }

    if (labelChanged) payload.label = form.label.trim();
    if (titleChanged) payload.account_title = form.account_title.trim();
    if (instructionsChanged) payload.instructions = form.instructions.trim() || null;
    if (orderChanged) payload.display_order = Number(form.display_order) || 0;

    return { isDirty, payload };
  };

  const isFormValid = (): boolean => {
    const reasonValid = formState.reason.trim().length >= 3 && formState.reason.trim().length <= 500;
    if (!reasonValid) return false;

    if (editingAccount) {
      const { isDirty } = computeEditChanges(editingAccount, formState);
      if (!isDirty) return false;
    }

    const labelValid = formState.label.trim().length > 0 && formState.label.trim().length <= 100;
    const titleValid = formState.account_title.trim().length > 0 && formState.account_title.trim().length <= 120;
    const orderValid = formState.display_order >= 0 && Number.isInteger(Number(formState.display_order));
    const instructionsValid = formState.instructions.trim().length <= 1000;

    if (!labelValid || !titleValid || !orderValid || !instructionsValid) {
      return false;
    }

    if (formState.method === 'bank_transfer') {
      const providerValid = formState.provider_name.trim().length > 0 && formState.provider_name.trim().length <= 100;
      const numberOrIbanValid = formState.account_number.trim().length > 0 || formState.iban.trim().length > 0;
      return providerValid && numberOrIbanValid;
    }

    if (formState.method === 'raast') {
      return formState.raast_id.trim().length > 0 && formState.raast_id.trim().length <= 50;
    }

    if (formState.method === 'easypaisa' || formState.method === 'jazzcash') {
      return formState.account_number.trim().length > 0 && formState.account_number.trim().length <= 50;
    }

    return false;
  };

  const handleSaveAdd = () => {
    if (!isFormValid()) return;

    const base = {
      reason: formState.reason.trim(),
      method: formState.method,
      label: formState.label.trim(),
      account_title: formState.account_title.trim(),
      instructions: formState.instructions.trim() || null,
      display_order: Number(formState.display_order) || 0,
      is_active: formState.is_active,
    };

    let payload: CreateReceivingAccountPayload;
    if (formState.method === 'bank_transfer') {
      payload = {
        ...base,
        provider_name: formState.provider_name.trim() || null,
        account_number: formState.account_number.trim() || null,
        iban: formState.iban.trim() || null,
        raast_id: null,
      };
    } else if (formState.method === 'raast') {
      payload = {
        ...base,
        provider_name: null,
        account_number: null,
        iban: null,
        raast_id: formState.raast_id.trim() || null,
      };
    } else {
      payload = {
        ...base,
        provider_name: formState.provider_name.trim() || null,
        account_number: formState.account_number.trim() || null,
        iban: null,
        raast_id: null,
      };
    }

    createMutation.mutate(payload);
  };

  const handleSaveEdit = () => {
    if (!editingAccount || !isFormValid()) return;
    const { payload } = computeEditChanges(editingAccount, formState);
    updateMutation.mutate({ id: editingAccount.id, payload });
  };

  const handleStatusToggleSubmit = () => {
    if (!statusTargetAccount) return;
    const trimmedReason = statusReason.trim();
    if (trimmedReason.length < 3 || trimmedReason.length > 500) return;

    toggleStatusMutation.mutate({
      id: statusTargetAccount.id,
      isActive: !statusTargetAccount.is_active,
      reason: trimmedReason,
    });
  };

  const accounts = accountsQuery.data ?? [];

  return (
    <Card className="border-line shadow-subtle" data-testid="receiving-accounts-section">
      <CardHeader className="pb-4">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-2">
            <Wallet className="h-5 w-5 text-ink" />
            <div>
              <CardTitle className="text-base font-semibold text-ink">
                OrderPilot Receiving Accounts
              </CardTitle>
              <CardDescription className="text-xs text-ink-muted mt-0.5">
                These are the payment destinations restaurants use when topping up a prepaid wallet.
                Only active accounts are shown to restaurants; a wallet top-up method is offered only while it has an active account.
              </CardDescription>
            </div>
          </div>
          <Button
            size="sm"
            data-testid="add-receiving-account-btn"
            onClick={handleOpenAdd}
            className="self-start sm:self-center text-xs font-semibold bg-slate-900 text-white hover:bg-slate-800"
          >
            <Plus className="mr-1.5 h-3.5 w-3.5" />
            Add Receiving Account
          </Button>
        </div>
      </CardHeader>
      <CardContent>
        {accountsQuery.isLoading ? (
          <div className="space-y-3" data-testid="receiving-accounts-loading">
            <Skeleton className="h-20 w-full rounded-lg" />
            <Skeleton className="h-20 w-full rounded-lg" />
          </div>
        ) : accountsQuery.isError ? (
          <div
            className="flex flex-col items-center justify-center rounded-lg border border-danger/30 bg-danger-soft/50 p-6 text-center"
            data-testid="receiving-accounts-error"
          >
            <AlertCircle className="h-6 w-6 text-danger mb-2" />
            <p className="text-sm font-medium text-rose-900">Failed to load receiving accounts</p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => accountsQuery.refetch()}
              className="mt-3 text-xs"
            >
              <RefreshCw className="mr-1.5 h-3 w-3" />
              Retry
            </Button>
          </div>
        ) : accounts.length === 0 ? (
          <div
            className="flex flex-col items-center justify-center rounded-lg border border-dashed border-line bg-counter p-8 text-center"
            data-testid="receiving-accounts-empty"
          >
            <Building2 className="h-8 w-8 text-ink-subtle mb-2" />
            <p className="text-sm font-medium text-ink">No receiving accounts configured yet.</p>
            <p className="text-xs text-ink-muted mt-1 max-w-md">
              Restaurants will not have an OrderPilot payment destination until one is added.
            </p>
            <Button
              size="sm"
              variant="outline"
              onClick={handleOpenAdd}
              className="mt-4 text-xs font-semibold bg-paper"
            >
              <Plus className="mr-1.5 h-3.5 w-3.5" />
              Add First Account
            </Button>
          </div>
        ) : (
          <div className="grid grid-cols-1 gap-3.5" data-testid="receiving-accounts-list">
            {accounts.map((account) => {
              const MethodIcon = getMethodIcon(account.method);
              return (
                <div
                  key={account.id}
                  data-testid={`receiving-account-card-${account.id}`}
                  className={`flex flex-col gap-3 rounded-lg border p-4 transition-colors sm:flex-row sm:items-center sm:justify-between ${
                    account.is_active
                      ? 'border-line bg-paper shadow-sm'
                      : 'border-line bg-counter opacity-80'
                  }`}
                >
                  <div className="flex items-start gap-3.5">
                    <div className={`mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${
                      account.is_active ? 'bg-counter text-ink' : 'bg-slate-200/70 text-ink-muted'
                    }`}>
                      <MethodIcon className="h-4 w-4" />
                    </div>
                    <div className="space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="text-sm font-semibold text-ink">{account.label}</span>
                        <Badge variant="outline" className="text-xs font-medium text-ink-muted bg-counter">
                          {getMethodLabel(account.method)}
                        </Badge>
                        {account.is_active ? (
                          <Badge className="bg-accent-soft text-accent-strong border-accent/30 text-xs font-medium">
                            Active
                          </Badge>
                        ) : (
                          <Badge variant="outline" className="border-line-strong text-ink-muted text-xs font-medium">
                            Inactive
                          </Badge>
                        )}
                        <span className="text-xs font-mono text-ink-subtle">
                          Order: {account.display_order}
                        </span>
                      </div>

                      <div className="text-xs text-ink-muted space-y-0.5">
                        <div>
                          <span className="font-medium text-ink">Title: </span>
                          <span className="font-mono">{account.account_title}</span>
                        </div>
                        {account.provider_name && (
                          <div>
                            <span className="font-medium text-ink">Provider / Bank: </span>
                            <span>{account.provider_name}</span>
                          </div>
                        )}
                        {account.account_number && (
                          <div>
                            <span className="font-medium text-ink">
                              {account.method === 'bank_transfer' ? 'Account Number: ' : 'Wallet Number: '}
                            </span>
                            <span className="font-mono font-medium">{account.account_number}</span>
                          </div>
                        )}
                        {account.iban && (
                          <div>
                            <span className="font-medium text-ink">IBAN: </span>
                            <span className="font-mono">{account.iban}</span>
                          </div>
                        )}
                        {account.raast_id && (
                          <div>
                            <span className="font-medium text-ink">Raast ID: </span>
                            <span className="font-mono font-medium">{account.raast_id}</span>
                          </div>
                        )}
                        {account.instructions && (
                          <p className="text-xs italic text-ink-muted pt-0.5">
                            "{account.instructions}"
                          </p>
                        )}
                      </div>
                    </div>
                  </div>

                  <div className="flex items-center gap-2 self-end sm:self-center">
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => handleOpenEdit(account)}
                      className="min-h-11 sm:min-h-0 sm:h-8 text-xs font-medium text-ink bg-paper hover:bg-counter"
                    >
                      <Edit2 className="mr-1.5 h-3 w-3" />
                      Edit
                    </Button>
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => {
                        setStatusTargetAccount(account);
                        setStatusReason('');
                      }}
                      className={`min-h-11 sm:min-h-0 sm:h-8 text-xs font-medium ${
                        account.is_active
                          ? 'text-danger hover:bg-danger-soft hover:border-danger/30'
                          : 'text-accent-strong hover:bg-accent-soft hover:border-accent/30'
                      }`}
                    >
                      <Power className="mr-1.5 h-3 w-3" />
                      {account.is_active ? 'Disable' : 'Enable'}
                    </Button>
                  </div>
                </div>
              );
            })}
          </div>
        )}
      </CardContent>

      {/* Add / Edit Account Dialog */}
      <Dialog
        open={isAddOpen || editingAccount !== null}
        onOpenChange={(open) => {
          if (!open) {
            setIsAddOpen(false);
            setEditingAccount(null);
          }
        }}
      >
        <DialogContent className="max-w-lg max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>
              {editingAccount ? 'Edit Receiving Account' : 'Add Receiving Account'}
            </DialogTitle>
            <DialogDescription className="text-xs">
              Configure settlement destination details for OrderPilot weekly platform billing.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4 py-2">
            {/* Method selection */}
            <div className="space-y-1.5">
              <label className="text-xs font-semibold text-ink">Settlement Method</label>
              <div className="grid grid-cols-2 gap-2">
                {METHOD_OPTIONS.map((m) => {
                  const Icon = m.icon;
                  const isSelected = formState.method === m.id;
                  return (
                    <button
                      key={m.id}
                      type="button"
                      onClick={() => handleMethodChange(m.id)}
                      className={`flex items-center gap-2 rounded-lg border p-2.5 text-left transition-colors ${
                        isSelected
                          ? 'border-slate-900 bg-slate-900 text-white shadow-subtle'
                          : 'border-line bg-paper hover:bg-counter text-ink'
                      }`}
                    >
                      <Icon className="h-4 w-4 shrink-0" />
                      <div className="min-w-0">
                        <div className="text-xs font-semibold truncate">{m.label}</div>
                      </div>
                    </button>
                  );
                })}
              </div>
            </div>

            {/* Label */}
            <div className="space-y-1">
              <label htmlFor="receiving-account-label" className="text-xs font-semibold text-ink">
                Account Label <span className="text-danger">*</span>
              </label>
              <Input
                id="receiving-account-label"
                value={formState.label}
                onChange={(e) => setFormState({ ...formState, label: e.target.value })}
                placeholder="e.g. Primary Meezan Corporate"
                maxLength={100}
                className="text-xs"
              />
            </div>

            {/* Account Title */}
            <div className="space-y-1">
              <label htmlFor="receiving-account-title" className="text-xs font-semibold text-ink">
                Account Title (Beneficiary Name) <span className="text-danger">*</span>
              </label>
              <Input
                id="receiving-account-title"
                value={formState.account_title}
                onChange={(e) => setFormState({ ...formState, account_title: e.target.value })}
                placeholder="e.g. OrderPilot Technologies Pvt Ltd"
                maxLength={120}
                className="text-xs"
              />
            </div>

            {/* Method-specific fields */}
            {formState.method === 'bank_transfer' && (
              <div className="space-y-3 rounded-lg border border-line bg-counter p-3">
                <div className="space-y-1">
                  <label htmlFor="receiving-account-provider" className="text-xs font-semibold text-ink">
                    Bank / Provider Name <span className="text-danger">*</span>
                  </label>
                  <Input
                    id="receiving-account-provider"
                    value={formState.provider_name}
                    onChange={(e) => setFormState({ ...formState, provider_name: e.target.value })}
                    placeholder="e.g. Meezan Bank, HBL, Bank Alfalah"
                    maxLength={100}
                    className="text-xs bg-paper"
                  />
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div className="space-y-1">
                    <label htmlFor="receiving-account-number" className="text-xs font-semibold text-ink">
                      Account Number
                    </label>
                    <Input
                      id="receiving-account-number"
                      value={formState.account_number}
                      onChange={(e) => setFormState({ ...formState, account_number: e.target.value })}
                      placeholder="e.g. 01020304050607"
                      maxLength={50}
                      className="text-xs bg-paper font-mono"
                    />
                  </div>

                  <div className="space-y-1">
                    <label htmlFor="receiving-account-iban" className="text-xs font-semibold text-ink">
                      IBAN
                    </label>
                    <Input
                      id="receiving-account-iban"
                      value={formState.iban}
                      onChange={(e) => setFormState({ ...formState, iban: e.target.value })}
                      placeholder="e.g. PK64MEZN0001020304050607"
                      maxLength={50}
                      className="text-xs bg-paper font-mono"
                    />
                  </div>
                </div>
                <p className="text-xs text-ink-muted italic">
                  * At least an Account Number or IBAN must be provided for Bank Transfer.
                </p>
              </div>
            )}

            {formState.method === 'raast' && (
              <div className="space-y-3 rounded-lg border border-line bg-counter p-3">
                <div className="space-y-1">
                  <label htmlFor="receiving-account-raast-id" className="text-xs font-semibold text-ink">
                    Raast ID (Mobile Number / IBAN alias) <span className="text-danger">*</span>
                  </label>
                  <Input
                    id="receiving-account-raast-id"
                    value={formState.raast_id}
                    onChange={(e) => setFormState({ ...formState, raast_id: e.target.value })}
                    placeholder="e.g. 03001234567 or orderpilot@raast"
                    maxLength={50}
                    className="text-xs bg-paper font-mono"
                  />
                </div>
              </div>
            )}

            {(formState.method === 'easypaisa' || formState.method === 'jazzcash') && (
              <div className="space-y-3 rounded-lg border border-line bg-counter p-3">
                <div className="space-y-1">
                  <label htmlFor="receiving-account-number" className="text-xs font-semibold text-ink">
                    Wallet / Mobile Number <span className="text-danger">*</span>
                  </label>
                  <Input
                    id="receiving-account-number"
                    value={formState.account_number}
                    onChange={(e) => setFormState({ ...formState, account_number: e.target.value })}
                    placeholder="e.g. 03001234567"
                    maxLength={50}
                    className="text-xs bg-paper font-mono"
                  />
                </div>

                <div className="space-y-1">
                  <label htmlFor="receiving-account-provider" className="text-xs font-semibold text-ink">
                    Provider Name (Optional)
                  </label>
                  <Input
                    id="receiving-account-provider"
                    value={formState.provider_name}
                    onChange={(e) => setFormState({ ...formState, provider_name: e.target.value })}
                    placeholder={formState.method === 'easypaisa' ? 'Easypaisa / Telenor Bank' : 'JazzCash / Mobilink Bank'}
                    maxLength={100}
                    className="text-xs bg-paper"
                  />
                </div>
              </div>
            )}

            {/* Display Order & Active status (Active status in ADD mode only) */}
            <div className={`grid ${!editingAccount ? 'grid-cols-2' : 'grid-cols-1'} gap-3 items-center`}>
              <div className="space-y-1">
                <label htmlFor="receiving-account-display-order" className="text-xs font-semibold text-ink">
                  Display Order
                </label>
                <Input
                  id="receiving-account-display-order"
                  type="number"
                  min="0"
                  value={formState.display_order}
                  onChange={(e) => setFormState({ ...formState, display_order: parseInt(e.target.value, 10) || 0 })}
                  className="text-xs"
                />
              </div>

              {!editingAccount && (
                <div className="flex items-center justify-between gap-2 pt-5">
                  <label htmlFor="receiving-account-is-active" className="text-xs font-semibold text-ink cursor-pointer">
                    Active Status
                  </label>
                  <Switch
                    id="receiving-account-is-active"
                    checked={formState.is_active}
                    onCheckedChange={(checked) => setFormState({ ...formState, is_active: checked })}
                  />
                </div>
              )}
            </div>

            {/* Instructions */}
            <div className="space-y-1">
              <label htmlFor="receiving-account-instructions" className="text-xs font-semibold text-ink">
                Payment Instructions (Optional)
              </label>
              <Input
                id="receiving-account-instructions"
                value={formState.instructions}
                onChange={(e) => setFormState({ ...formState, instructions: e.target.value })}
                placeholder="e.g. Include COM reference in payment memo"
                maxLength={1000}
                className="text-xs"
              />
            </div>

            {/* Change Reason (Required) */}
            <div className="space-y-1 rounded-lg border border-warning/30 bg-warning-soft/50 p-3">
              <label htmlFor="receiving-account-reason" className="text-xs font-semibold text-amber-950">
                Reason for Change <span className="text-danger">*</span>
              </label>
              <Input
                id="receiving-account-reason"
                value={formState.reason}
                onChange={(e) => setFormState({ ...formState, reason: e.target.value })}
                placeholder="Explain why this account is being created or modified (3-500 chars)"
                minLength={3}
                maxLength={500}
                className="text-xs bg-paper border-warning/30"
              />
              <p className="text-xs text-warning">
                This reason will be permanently recorded in the Platform Policy Audit log.
              </p>
            </div>
          </div>

          <DialogFooter className="gap-2 sm:gap-0">
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                setIsAddOpen(false);
                setEditingAccount(null);
              }}
              className="text-xs"
            >
              Cancel
            </Button>
            <Button
              size="sm"
              data-testid="receiving-account-submit-btn"
              disabled={
                !isFormValid() ||
                createMutation.isPending ||
                updateMutation.isPending
              }
              onClick={editingAccount ? handleSaveEdit : handleSaveAdd}
              className="text-xs font-semibold bg-slate-900 text-white hover:bg-slate-800"
            >
              {editingAccount ? 'Save Account Changes' : 'Add Receiving Account'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Enable / Disable Status Confirmation Dialog */}
      <Dialog
        open={statusTargetAccount !== null}
        onOpenChange={(open) => {
          if (!open) {
            setStatusTargetAccount(null);
            setStatusReason('');
          }
        }}
      >
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>
              {statusTargetAccount?.is_active ? 'Disable Receiving Account' : 'Enable Receiving Account'}
            </DialogTitle>
            <DialogDescription className="text-xs mt-1 text-ink-muted">
              {statusTargetAccount?.is_active
                ? 'Disabling this account prevents it from appearing on future finalized weekly bills. Existing finalized bill snapshots are unchanged.'
                : 'Enabled accounts can appear on future finalized weekly bills.'}
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-3 py-2">
            <div className="rounded-lg border border-line bg-counter p-3 text-xs">
              <span className="font-semibold text-ink">{statusTargetAccount?.label}</span>
              <div className="text-ink-muted mt-0.5">{statusTargetAccount?.account_title}</div>
            </div>

            <div className="space-y-1">
              <label htmlFor="receiving-account-status-reason" className="text-xs font-semibold text-ink">
                Reason for Status Change <span className="text-danger">*</span>
              </label>
              <Input
                id="receiving-account-status-reason"
                value={statusReason}
                onChange={(e) => setStatusReason(e.target.value)}
                placeholder="Reason (3-500 characters)"
                minLength={3}
                maxLength={500}
                className="text-xs"
              />
            </div>
          </div>

          <DialogFooter className="gap-2 sm:gap-0">
            <Button
              variant="outline"
              size="sm"
              onClick={() => {
                setStatusTargetAccount(null);
                setStatusReason('');
              }}
              className="text-xs"
            >
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={
                statusReason.trim().length < 3 ||
                statusReason.trim().length > 500 ||
                toggleStatusMutation.isPending
              }
              onClick={handleStatusToggleSubmit}
              className={`text-xs font-semibold ${
                statusTargetAccount?.is_active
                  ? 'bg-danger hover:bg-danger text-white'
                  : 'bg-accent hover:bg-accent-strong text-white'
              }`}
            >
              {statusTargetAccount?.is_active ? 'Disable Account' : 'Enable Account'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
