import React, { useState, useEffect } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
  Loader2,
  Calendar,
  Users,
  CreditCard,
  GitCommit,
  CheckCircle2,
  XCircle,
  Clock,
  Eye,
  EyeOff,
  Archive,
  Edit3,
  Sparkles,
  AlertCircle,
} from 'lucide-react';
import { toast } from 'sonner';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../../components/ui/dialog';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';
import { Input } from '../../../components/ui/input';
import {
  subscriptionBillingAdminApi,
  formatPkrMinor,
  KNOWN_FEATURES,
  type AdminPlanDetail,
} from '../api/subscriptionBillingAdminApi';
import { CreateVersionModal } from './CreateVersionModal';
import { ArchivePlanConfirmDialog } from './ArchivePlanConfirmDialog';
import { Link } from 'react-router-dom';

interface PlanManagementSheetProps {
  planId: string | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

export function PlanManagementSheet({ planId, open, onOpenChange }: PlanManagementSheetProps) {
  const queryClient = useQueryClient();

  const [activeTab, setActiveTab] = useState<'overview' | 'history' | 'subscribers'>('overview');
  const [subscriberPage, setSubscriberPage] = useState(1);
  const [versionModalOpen, setVersionModalOpen] = useState(false);
  const [archiveDialogOpen, setArchiveDialogOpen] = useState(false);
  const [publishConfirmOpen, setPublishConfirmOpen] = useState(false);
  const [unpublishConfirmOpen, setUnpublishConfirmOpen] = useState(false);

  // Metadata editing state
  const [editName, setEditName] = useState('');
  const [editDesc, setEditDesc] = useState('');
  const [isEditingMeta, setIsEditingMeta] = useState(false);

  const {
    data: planDetail,
    isLoading,
    isError,
    refetch,
  } = useQuery({
    queryKey: ['superadmin', 'subscription-plan-detail', planId],
    queryFn: async () => {
      if (!planId) return null;
      return subscriptionBillingAdminApi.plan(planId);
    },
    enabled: Boolean(planId) && open,
  });
  const subscribers = useQuery({
    queryKey: ['superadmin', 'subscription-plan-subscribers', planId, subscriberPage],
    queryFn: () => subscriptionBillingAdminApi.planSubscribers(planId!, subscriberPage),
    enabled: Boolean(planId) && open && activeTab === 'subscribers',
  });

  useEffect(() => {
    if (planDetail) {
      setEditName(planDetail.name);
      setEditDesc(planDetail.description || '');
      setIsEditingMeta(false);
    }
  }, [planDetail]);

  const updateMetaMutation = useMutation({
    mutationFn: async () => {
      if (!planId) return;
      return subscriptionBillingAdminApi.updatePlan(planId, {
        name: editName.trim() || undefined,
        description: editDesc.trim() || null,
      });
    },
    onSuccess: (updated) => {
      toast.success('Plan details updated successfully');
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plan-detail', planId] });
      setIsEditingMeta(false);
    },
    onError: (err: any) => {
      toast.error(err?.message || 'Failed to update plan metadata');
    },
  });

  const publishMutation = useMutation({
    mutationFn: async () => {
      if (!planId) return;
      return subscriptionBillingAdminApi.publishPlan(planId);
    },
    onSuccess: () => {
      toast.success('Plan published to public catalog');
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plan-detail', planId] });
      setPublishConfirmOpen(false);
    },
    onError: (err: any) => {
      toast.error(err?.message || 'Failed to publish plan');
    },
  });

  const unpublishMutation = useMutation({
    mutationFn: async () => {
      if (!planId) return;
      return subscriptionBillingAdminApi.unpublishPlan(planId);
    },
    onSuccess: () => {
      toast.success('Plan unpublished from public catalog');
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-plans'] });
      queryClient.invalidateQueries({ queryKey: ['superadmin', 'subscription-plan-detail', planId] });
      setUnpublishConfirmOpen(false);
    },
    onError: (err: any) => {
      toast.error(err?.message || 'Failed to unpublish plan');
    },
  });

  const now = new Date();
  const currentVersion = planDetail?.current_version ?? null;
  const versionsList = planDetail?.versions || [];

  return (
    <>
      <Sheet open={open} onOpenChange={onOpenChange}>
        <SheetContent side="right" className="w-full sm:max-w-2xl overflow-y-auto p-6 flex flex-col">
          {isLoading ? (
            <div className="flex-1 flex flex-col items-center justify-center gap-2 py-20 text-slate-400">
              <Loader2 className="w-8 h-8 animate-spin" />
              <p className="text-xs">Loading plan configuration...</p>
            </div>
          ) : isError || !planDetail ? (
            <div className="flex-1 flex flex-col items-center justify-center gap-3 py-20 text-center">
              <AlertCircle className="w-8 h-8 text-rose-500" />
              <h3 className="text-sm font-bold text-slate-800">Unable to load plan details</h3>
              <p className="text-xs text-slate-500">The requested plan could not be retrieved from the server.</p>
              <Button size="sm" variant="outline" onClick={() => refetch()}>
                Retry
              </Button>
            </div>
          ) : (
            <>
              {/* Header */}
              <SheetHeader className="pb-4 border-b border-slate-100">
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                  <div className="space-y-1">
                    <div className="flex items-center gap-2">
                      <SheetTitle className="text-lg font-bold text-slate-900">{planDetail.name}</SheetTitle>
                      {planDetail.is_active ? (
                        planDetail.is_public ? (
                          <Badge className="border-emerald-200 bg-emerald-50 text-emerald-700" variant="outline">
                            Published
                          </Badge>
                        ) : (
                          <Badge className="border-amber-200 bg-amber-50 text-amber-700" variant="outline">
                            Unpublished
                          </Badge>
                        )
                      ) : (
                        <Badge className="border-slate-200 bg-slate-100 text-slate-600" variant="outline">
                          Archived
                        </Badge>
                      )}
                    </div>
                    <div className="flex items-center gap-2 text-xs text-slate-500">
                      <code className="px-1.5 py-0.5 rounded bg-slate-100 font-mono text-[11px] text-slate-600">
                        {planDetail.slug}
                      </code>
                      <span>·</span>
                      <span>
                        {currentVersion ? `Current Active: v${currentVersion.version}` : 'No active version'}
                      </span>
                      <span>· {planDetail.subscriber_count ?? 0} current subscribers</span>
                    </div>
                  </div>

                  {/* Actions Header */}
                  <div className="flex items-center gap-1.5 flex-wrap">
                    <Button
                      size="sm"
                      onClick={() => setVersionModalOpen(true)}
                      className="bg-purple-600 hover:bg-purple-700 text-white text-xs h-8"
                    >
                      <GitCommit className="w-3.5 h-3.5 mr-1" />
                      New Version
                    </Button>

                    {planDetail.is_active && (
                      <>
                        {planDetail.is_public ? (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setUnpublishConfirmOpen(true)}
                            disabled={unpublishMutation.isPending}
                            className="text-xs h-8 border-slate-200 text-slate-700 hover:bg-slate-50"
                          >
                            {unpublishMutation.isPending ? (
                              <Loader2 className="w-3.5 h-3.5 mr-1 animate-spin" />
                            ) : (
                              <EyeOff className="w-3.5 h-3.5 mr-1" />
                            )}
                            Unpublish
                          </Button>
                        ) : (
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setPublishConfirmOpen(true)}
                            disabled={publishMutation.isPending}
                            className="text-xs h-8 border-emerald-200 text-emerald-700 hover:bg-emerald-50"
                          >
                            {publishMutation.isPending ? (
                              <Loader2 className="w-3.5 h-3.5 mr-1 animate-spin" />
                            ) : (
                              <Eye className="w-3.5 h-3.5 mr-1" />
                            )}
                            Publish
                          </Button>
                        )}

                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() => setArchiveDialogOpen(true)}
                          className="text-xs h-8 text-rose-600 border-rose-200 hover:bg-rose-50"
                        >
                          <Archive className="w-3.5 h-3.5 mr-1" />
                          Archive
                        </Button>
                      </>
                    )}
                  </div>
                </div>

                {/* Navigation Tabs */}
                <div className="flex gap-2 pt-3">
                  <button
                    type="button"
                    onClick={() => setActiveTab('overview')}
                    className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
                      activeTab === 'overview'
                        ? 'bg-slate-900 text-white shadow-xs'
                        : 'text-slate-600 hover:text-slate-900 bg-slate-100'
                    }`}
                  >
                    Current Terms & Features
                  </button>
                  <button
                    type="button"
                    onClick={() => setActiveTab('history')}
                    className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors flex items-center gap-1.5 ${
                      activeTab === 'history'
                        ? 'bg-slate-900 text-white shadow-xs'
                        : 'text-slate-600 hover:text-slate-900 bg-slate-100'
                    }`}
                  >
                    <span>Version History</span>
                    <Badge variant="outline" className="text-[10px] px-1 py-0 bg-white/20 border-transparent">
                      {versionsList.length}
                    </Badge>
                  </button>
                  <button type="button" onClick={() => setActiveTab('subscribers')} className={`px-3 py-1.5 rounded-lg text-xs font-semibold ${activeTab === 'subscribers' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700'}`}>Subscribers ({planDetail.subscriber_count ?? 0})</button>
                </div>
              </SheetHeader>

              {/* Tab 1: Overview */}
              {activeTab === 'overview' && (
                <div className="space-y-5 pt-4">
                  {/* Current Key Metrics Cards */}
                  <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div className="p-3.5 rounded-2xl border border-slate-200 bg-white shadow-xs space-y-1">
                      <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider flex items-center gap-1">
                        <CreditCard className="w-3.5 h-3.5 text-slate-400" />
                        Effective Price
                      </span>
                      <p className="text-xl font-bold text-slate-900">
                        {formatPkrMinor(planDetail.price_minor)}
                      </p>
                      <p className="text-[11px] text-slate-400">per month (PKR)</p>
                    </div>

                    <div className="p-3.5 rounded-2xl border border-slate-200 bg-white shadow-xs space-y-1">
                      <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider flex items-center gap-1">
                        <Users className="w-3.5 h-3.5 text-slate-400" />
                        Staff Seats
                      </span>
                      <p className="text-xl font-bold text-slate-900">
                        {planDetail.staff_limit ?? planDetail.max_staff_users ?? '—'}
                      </p>
                      <p className="text-[11px] text-slate-400">authorized members</p>
                    </div>

                    <div className="p-3.5 rounded-2xl border border-slate-200 bg-white shadow-xs space-y-1">
                      <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider flex items-center gap-1">
                        <Sparkles className="w-3.5 h-3.5 text-slate-400" />
                        Included Features
                      </span>
                      <p className="text-xl font-bold text-slate-900">
                        {Object.values(planDetail.features || {}).filter(Boolean).length}
                      </p>
                      <p className="text-[11px] text-slate-400">of {KNOWN_FEATURES.length} platform features</p>
                    </div>
                  </div>

                  {/* Edit Plan Metadata Card */}
                  <div className="p-4 rounded-2xl border border-slate-200 bg-white shadow-xs space-y-3">
                    <div className="flex items-center justify-between">
                      <h4 className="text-xs font-bold text-slate-900 uppercase tracking-wider">
                        Non-Financial Metadata
                      </h4>
                      {!isEditingMeta && (
                        <Button
                          size="sm"
                          variant="ghost"
                          onClick={() => setIsEditingMeta(true)}
                          className="h-7 text-xs text-slate-600 hover:text-slate-900"
                        >
                          <Edit3 className="w-3 h-3 mr-1" />
                          Edit Details
                        </Button>
                      )}
                    </div>

                    {isEditingMeta ? (
                      <div className="space-y-3">
                        <div className="space-y-1">
                          <label className="text-xs font-semibold text-slate-700">Plan Display Name</label>
                          <Input
                            value={editName}
                            onChange={(e) => setEditName(e.target.value)}
                            className="h-8 text-xs"
                          />
                        </div>
                        <div className="space-y-1">
                          <label className="text-xs font-semibold text-slate-700">Description</label>
                          <textarea
                            rows={2}
                            value={editDesc}
                            onChange={(e) => setEditDesc(e.target.value)}
                            className="w-full text-xs p-2 rounded-lg border border-slate-200 focus:outline-none focus:ring-1 focus:ring-slate-400"
                          />
                        </div>
                        <div className="flex items-center justify-end gap-2 pt-1">
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => {
                              setEditName(planDetail.name);
                              setEditDesc(planDetail.description || '');
                              setIsEditingMeta(false);
                            }}
                            disabled={updateMetaMutation.isPending}
                            className="h-7 text-xs"
                          >
                            Cancel
                          </Button>
                          <Button
                            size="sm"
                            onClick={() => updateMetaMutation.mutate()}
                            disabled={updateMetaMutation.isPending}
                            className="h-7 text-xs bg-slate-900 text-white"
                          >
                            {updateMetaMutation.isPending && <Loader2 className="w-3 h-3 mr-1 animate-spin" />}
                            Save Details
                          </Button>
                        </div>
                      </div>
                    ) : (
                      <div className="space-y-1 text-xs">
                        <p className="font-semibold text-slate-900">{planDetail.name}</p>
                        <p className="text-slate-500">
                          {planDetail.description || 'No description provided for this tier.'}
                        </p>
                      </div>
                    )}
                  </div>

                  {/* Included Features Snapshot Checklist */}
                  <div className="space-y-2">
                    <h4 className="text-xs font-bold text-slate-900 uppercase tracking-wider">
                      Authoritative Feature Entitlements
                    </h4>
                    <p className="text-[11px] text-slate-500">
                      Entitlements resolved from the currently active immutable plan version.
                    </p>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 pt-1">
                      {KNOWN_FEATURES.map((feat) => {
                        const isEnabled = Boolean(planDetail.features?.[feat.key]);
                        return (
                          <div
                            key={feat.key}
                            className={`p-2.5 rounded-xl border flex items-center justify-between text-xs ${
                              isEnabled
                                ? 'border-emerald-200 bg-emerald-50/30'
                                : 'border-slate-100 bg-slate-50/50 opacity-60'
                            }`}
                          >
                            <div>
                              <span className="font-semibold text-slate-900">{feat.name}</span>
                              <p className="text-[10px] text-slate-500">{feat.description}</p>
                            </div>
                            {isEnabled ? (
                              <CheckCircle2 className="w-4 h-4 text-emerald-600 shrink-0 ml-2" />
                            ) : (
                              <XCircle className="w-4 h-4 text-slate-300 shrink-0 ml-2" />
                            )}
                          </div>
                        );
                      })}
                    </div>
                  </div>
                </div>
              )}

              {activeTab === 'subscribers' && <div className="space-y-3 pt-4">
                <p className="text-xs text-slate-500">Current Monthly contracts pinned to this plan. Catalog versions never automatically change existing subscriptions.</p>
                {subscribers.isLoading ? <p className="text-sm text-slate-500">Loading subscribers…</p> : subscribers.isError ? <div className="text-sm text-rose-700">Could not load subscribers. <Button size="sm" variant="outline" onClick={() => subscribers.refetch()}>Retry</Button></div> : subscribers.data?.data.length === 0 ? <p className="text-sm text-slate-500">No current subscribers.</p> : <div className="divide-y divide-slate-100">{subscribers.data?.data.map((row) => <div key={row.business.id} className="flex items-center justify-between gap-3 py-3 text-sm"><div><p className="font-medium">{row.business.name}</p><p className="text-xs text-slate-500">Pinned v{row.plan_version?.version ?? '—'} · {row.status} · Covered until {row.current_period_end ? new Date(row.current_period_end).toLocaleDateString() : 'not set'}</p><p className="text-xs text-slate-500">Scheduled plan changes are not yet available.</p></div><Link to={`/admin/businesses/${row.business.id}`} className="shrink-0 text-xs text-emerald-700 underline">Business 360</Link></div>)}</div>}
                {(subscribers.data?.meta.last_page ?? 0) > 1 && <div className="flex justify-end items-center gap-2 text-xs"><Button size="sm" variant="outline" disabled={subscriberPage <= 1} onClick={() => setSubscriberPage(subscriberPage - 1)}>Previous</Button>{subscriberPage} / {subscribers.data!.meta.last_page}<Button size="sm" variant="outline" disabled={subscriberPage >= subscribers.data!.meta.last_page} onClick={() => setSubscriberPage(subscriberPage + 1)}>Next</Button></div>}
              </div>}

              {/* Tab 2: Version History */}
              {activeTab === 'history' && (
                <div className="space-y-4 pt-4">
                  <div className="flex items-center justify-between">
                    <div>
                      <h4 className="text-xs font-bold text-slate-900 uppercase tracking-wider">
                        Plan Versions & Audit Trail
                      </h4>
                      <p className="text-[11px] text-slate-500">
                        Historical versions are immutable (Read-only). Disabled actions prevent unintended modifications.
                      </p>
                    </div>
                    <Button
                      size="sm"
                      onClick={() => setVersionModalOpen(true)}
                      className="bg-purple-600 hover:bg-purple-700 text-white text-xs h-7"
                    >
                      <GitCommit className="w-3 h-3 mr-1" />
                      New Version
                    </Button>
                  </div>

                  <div className="space-y-3">
                    {versionsList.map((ver) => {
                      const fromDate = ver.effective_from ? new Date(ver.effective_from) : null;
                      const untilDate = ver.effective_until ? new Date(ver.effective_until) : null;
                      const isFuture = fromDate && fromDate > now;
                      const isCurrent =
                        (!fromDate || fromDate <= now) && (!untilDate || untilDate > now);
                      const isHistorical = untilDate && untilDate <= now;

                      return (
                        <div
                          key={ver.id}
                          className={`p-4 rounded-2xl border space-y-2.5 transition-colors ${
                            isCurrent
                              ? 'border-emerald-300 bg-emerald-50/20 shadow-xs'
                              : isFuture
                              ? 'border-amber-300 bg-amber-50/20 shadow-xs'
                              : 'border-slate-200 bg-slate-50/50'
                          }`}
                        >
                          <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2">
                              <span className="font-mono text-xs font-bold px-2 py-0.5 rounded bg-slate-900 text-white">
                                v{ver.version}
                              </span>
                              {isCurrent && (
                                <Badge
                                  className="border-emerald-200 bg-emerald-100 text-emerald-800 text-[10px]"
                                  variant="outline"
                                >
                                  Current Active
                                </Badge>
                              )}
                              {isFuture && (
                                <Badge
                                  className="border-amber-200 bg-amber-100 text-amber-800 text-[10px]"
                                  variant="outline"
                                >
                                  Scheduled
                                </Badge>
                              )}
                              {isHistorical && (
                                <Badge
                                  className="border-slate-200 bg-slate-100 text-slate-600 text-[10px]"
                                  variant="outline"
                                >
                                  Read-only
                                </Badge>
                              )}
                            </div>

                            <div className="text-right text-xs">
                              <span className="font-bold text-slate-900">{formatPkrMinor(ver.price_minor)}</span>
                              <span className="text-slate-400"> / mo</span>
                              <span className="text-slate-300 mx-1.5">|</span>
                              <span className="text-slate-600 font-medium">{ver.staff_limit} seats</span>
                            </div>
                          </div>

                          <div className="p-2.5 rounded-xl bg-white border border-slate-200/80 text-xs space-y-1">
                            <p className="font-semibold text-slate-800">Reason: &ldquo;{ver.reason}&rdquo;</p>
                            <div className="flex flex-wrap items-center gap-3 text-[11px] text-slate-500 pt-0.5">
                              <span>
                                Effective: {fromDate ? fromDate.toLocaleDateString() : 'Initial launch'}
                                {untilDate && ` — ${untilDate.toLocaleDateString()}`}
                              </span>
                              {ver.creator && (
                                <span>
                                  Created by: <strong className="text-slate-700">{ver.creator.name}</strong>
                                </span>
                              )}
                            </div>
                          </div>

                          {/* Features summary for this version */}
                          <div className="flex flex-wrap gap-1 text-[10px]">
                            {KNOWN_FEATURES.filter((f) => ver.features?.[f.key]).map((f) => (
                              <Badge key={f.key} variant="outline" className="border-slate-200 bg-white text-slate-600">
                                {f.name}
                              </Badge>
                            ))}
                          </div>
                        </div>
                      );
                    })}
                  </div>
                </div>
              )}
            </>
          )}
        </SheetContent>
      </Sheet>

      {/* New Version Modal */}
      {planDetail && (
        <CreateVersionModal
          planId={planDetail.id}
          planName={planDetail.name}
          currentVersion={currentVersion}
          latestVersion={versionsList[0] || null}
          subscriberCount={planDetail.subscriber_count ?? 0}
          open={versionModalOpen}
          onOpenChange={setVersionModalOpen}
          onSuccess={() => refetch()}
        />
      )}

      {/* Archive Confirm Dialog */}
      {planDetail && (
        <ArchivePlanConfirmDialog
          planId={planDetail.id}
          planName={planDetail.name}
          open={archiveDialogOpen}
          onOpenChange={setArchiveDialogOpen}
          onSuccess={() => refetch()}
        />
      )}

      {/* Publish Confirm Dialog */}
      {planDetail && (
        <Dialog open={publishConfirmOpen} onOpenChange={setPublishConfirmOpen}>
          <DialogContent className="sm:max-w-md">
            <DialogHeader>
              <DialogTitle className="flex items-center gap-2 text-slate-900">
                <Eye className="w-5 h-5 text-emerald-600" />
                Publish Plan
              </DialogTitle>
              <DialogDescription className="text-slate-600 text-xs pt-1">
                Publishing this plan will make it immediately visible in the public catalog for new subscriptions. Are you sure you want to publish <strong className="text-slate-800">{planDetail.name}</strong>?
              </DialogDescription>
            </DialogHeader>
            <DialogFooter className="flex gap-2 justify-end pt-3">
              <Button
                variant="outline"
                size="sm"
                onClick={() => setPublishConfirmOpen(false)}
                disabled={publishMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                size="sm"
                onClick={() => publishMutation.mutate()}
                disabled={publishMutation.isPending}
                className="bg-emerald-600 hover:bg-emerald-700 text-white"
              >
                {publishMutation.isPending && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                Confirm Publish
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}

      {/* Unpublish Confirm Dialog */}
      {planDetail && (
        <Dialog open={unpublishConfirmOpen} onOpenChange={setUnpublishConfirmOpen}>
          <DialogContent className="sm:max-w-md">
            <DialogHeader>
              <DialogTitle className="flex items-center gap-2 text-slate-900">
                <EyeOff className="w-5 h-5 text-amber-600" />
                Unpublish Plan
              </DialogTitle>
              <DialogDescription className="text-slate-600 text-xs pt-1">
                Unpublishing this plan will hide it from the public catalog. Existing subscribers will retain their access. Are you sure you want to unpublish <strong className="text-slate-800">{planDetail.name}</strong>?
              </DialogDescription>
            </DialogHeader>
            <DialogFooter className="flex gap-2 justify-end pt-3">
              <Button
                variant="outline"
                size="sm"
                onClick={() => setUnpublishConfirmOpen(false)}
                disabled={unpublishMutation.isPending}
              >
                Cancel
              </Button>
              <Button
                size="sm"
                onClick={() => unpublishMutation.mutate()}
                disabled={unpublishMutation.isPending}
                className="bg-amber-600 hover:bg-amber-700 text-white"
              >
                {unpublishMutation.isPending && <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" />}
                Confirm Unpublish
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </>
  );
}
