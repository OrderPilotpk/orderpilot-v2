import { useState } from 'react';
import { useRestoreFocus } from './useRestoreFocus';
import { Plus } from 'lucide-react';
import { useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../../components/ui/table';
import { Skeleton } from '../../../../components/ui/skeleton';
import { FinanceSectionHeader } from '../FinanceSectionHeader';
import { PlanEditorSheet } from './PlanEditorSheet';
import { DiffList, PlanHistoryDialog } from './PlanHistoryDialog';
import { PlanReasonDialog } from './PlanReasonDialog';
import { PresentationDialog } from './PresentationDialog';
import { usePlanCatalog, usePlanMutations, usePlans } from './planApi';
import { PUBLICATION_OFF_MESSAGE, publicationEnabled, describeDiff, diffVersions, formatPrice, mapPlanError, validateDependencies, dependencyMessage, type PlanErrorInfo } from './planLogic';
import type { Plan, PlanStatus } from './planTypes';

const FILTERS: Array<{ value: PlanStatus | 'all'; label: string }> = [
  { value: 'all', label: 'All' }, { value: 'draft', label: 'Draft' }, { value: 'published', label: 'Published' }, { value: 'archived', label: 'Archived' },
];
const STATUS_VARIANT: Record<PlanStatus, 'success' | 'warning' | 'neutral'> = { published: 'success', draft: 'warning', archived: 'neutral' };
const STATUS_LABEL: Record<PlanStatus, string> = { published: 'Published', draft: 'Draft', archived: 'Archived' };

type Action =
  | { kind: 'edit'; plan: Plan | null }
  | { kind: 'publish' | 'archive' | 'restore' | 'delete' | 'present' | 'history'; plan: Plan };

export const subscribersText = (value: number | null | undefined): string => (value == null ? '—' : value.toLocaleString('en-PK'));

function PlanBadges({ plan }: { plan: Plan }) {
  return (
    <div className="flex flex-wrap gap-1.5">
      <Badge variant={STATUS_VARIANT[plan.status]} data-testid="badge-status">{STATUS_LABEL[plan.status]}</Badge>
      <Badge variant="outline" data-testid="badge-visibility">{plan.visibility === 'public' ? 'Public' : 'Private'}</Badge>
      {plan.is_recommended && <Badge variant="success" data-testid="badge-recommended">Recommended</Badge>}
      {plan.draft_version && plan.current_version && <Badge variant="warning" data-testid="badge-draft-ahead">Draft ahead of published</Badge>}
    </div>
  );
}

function PriceCell({ plan }: { plan: Plan }) {
  const live = plan.current_version;
  const draft = plan.draft_version;
  if (!live && !draft) return <span className="text-ink-muted">No version yet</span>;
  return (
    <div>
      {live ? <span className="font-semibold text-ink" data-testid="plan-price">{formatPrice(live.price_minor)} <span className="font-normal text-ink-muted">per month · v{live.version}</span></span>
        : <span className="text-ink-muted">Not published</span>}
      {draft && <p className="text-xs text-ink-muted" data-testid="plan-draft-price">Draft: {formatPrice(draft.price_minor)} per month</p>}
    </div>
  );
}

function RowActions({ plan, onAction, canPublishNow, nameId }: { plan: Plan; onAction: (a: Action) => void; canPublishNow: boolean; nameId: string }) {
  const canPublish = !!plan.draft_version && plan.status !== 'archived';
  // Every action button repeats across rows, so each one is described by the plan it acts on (the name stays short and stable).
  return (
    <div className="flex flex-wrap gap-1.5" role="group" aria-labelledby={nameId}>
      {plan.status !== 'archived' && <Button size="sm" variant="outline" aria-describedby={nameId} onClick={() => onAction({ kind: 'edit', plan })}>{plan.draft_version ? 'Edit draft' : 'New draft'}</Button>}
      {canPublish && <Button size="sm" disabled={!canPublishNow} title={canPublishNow ? undefined : PUBLICATION_OFF_MESSAGE} aria-describedby={canPublishNow ? nameId : `${nameId} publication-off`} onClick={() => onAction({ kind: 'publish', plan })}>Publish…</Button>}
      <Button size="sm" variant="outline" aria-describedby={nameId} onClick={() => onAction({ kind: 'present', plan })}>Presentation…</Button>
      <Button size="sm" variant="outline" aria-describedby={nameId} onClick={() => onAction({ kind: 'history', plan })}>History</Button>
      {plan.status === 'archived'
        ? <Button size="sm" variant="outline" aria-describedby={nameId} onClick={() => onAction({ kind: 'restore', plan })}>Restore…</Button>
        : <Button size="sm" variant="outline" aria-describedby={nameId} onClick={() => onAction({ kind: 'archive', plan })}>Archive…</Button>}
      {!plan.current_version && <Button size="sm" variant="ghost" className="text-danger" aria-describedby={nameId} onClick={() => onAction({ kind: 'delete', plan })}>Delete</Button>}
    </div>
  );
}

function ListSkeleton() {
  return (
    <div className="space-y-3" role="status" aria-label="Loading plans" data-testid="plans-loading">
      {[0, 1, 2].map((i) => <Skeleton key={i} className="h-16 w-full" />)}
    </div>
  );
}

/**
 * SuperAdmin Plan Builder: the plans, their current and draft versions, and every audited action on them. Everything shown comes from the
 * plan APIs and the plan catalog; this page contains no plan names, prices, feature lists or counts of its own.
 */
export function PlanBuilder() {
  const [params, setParams] = useSearchParams();
  const raw = params.get('ps');
  const filter: PlanStatus | 'all' = FILTERS.some((f) => f.value === raw) ? (raw as PlanStatus | 'all') : 'all';
  const plans = usePlans(filter === 'all' ? undefined : filter);
  const catalog = usePlanCatalog();
  const mutations = usePlanMutations();
  const [action, setAction] = useState<Action | null>(null);
  const [error, setError] = useState<PlanErrorInfo | null>(null);
  const { remember, onCloseAutoFocus } = useRestoreFocus('[data-testid="new-plan"]');
  const openAction = (next: Action) => { remember(); setAction(next); };
  const close = () => { setAction(null); setError(null); };

  const run = async (op: () => Promise<unknown>, success: string) => {
    setError(null);
    try { await op(); toast.success(success); close(); } catch (e) { setError(mapPlanError(e, catalog.data)); }
  };

  const target = action && action.kind !== 'edit' ? action.plan : null;
  const publishDiff = target && action?.kind === 'publish' && target.draft_version
    ? describeDiff(diffVersions(target.current_version, target.draft_version, catalog.data)) : [];
  const publishIssues = target && action?.kind === 'publish' && target.draft_version && catalog.data
    ? validateDependencies(catalog.data, target.draft_version.features).map((i) => dependencyMessage(catalog.data!, i)) : [];

  const publishOn = publicationEnabled(catalog.data);
  const list = plans.data ?? [];
  const setFilter = (value: string) => { const next = new URLSearchParams(params); if (value === 'all') next.delete('ps'); else next.set('ps', value); setParams(next, { replace: true }); };

  return (
    <div className="space-y-4" data-testid="plan-builder">
      <FinanceSectionHeader
        title="Plans"
        purpose="Build monthly plans, preview the pricing card, and publish versions. Published versions never change; every change asks for a reason and is audited."
        actions={<Button onClick={() => openAction({ kind: 'edit', plan: null })} disabled={!catalog.data} data-testid="new-plan"><Plus className="mr-1 h-4 w-4" aria-hidden="true" />New plan</Button>}
      />
      <div role="group" aria-label="Plan status filter" className="flex flex-wrap gap-1">
        {FILTERS.map((f) => (
          <button key={f.value} type="button" aria-pressed={filter === f.value} onClick={() => setFilter(f.value)}
            className={`min-h-11 rounded-lg border px-3 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-0 ${filter === f.value ? 'border-emerald-600 bg-accent-soft text-accent-strong' : 'border-line text-ink-muted'}`}>
            {f.label}
          </button>
        ))}
      </div>

      {catalog.data && !publishOn && (
        <p id="publication-off" role="status" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="publication-off">{PUBLICATION_OFF_MESSAGE}</p>
      )}
      {catalog.isError && (
        <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="catalog-error">
          The feature catalog could not be loaded, so plans cannot be created or edited right now.
          <Button size="sm" variant="outline" className="ml-2" onClick={() => void catalog.refetch()}>Retry</Button>
        </p>
      )}

      {plans.isLoading ? <ListSkeleton />
        : plans.isError ? (
          <div role="alert" className="rounded-xl border border-danger/30 bg-danger-soft p-4 text-center text-sm text-danger" data-testid="plans-error">
            <p className="font-semibold">The plans could not be loaded.</p>
            <Button variant="outline" size="sm" className="mt-2" onClick={() => void plans.refetch()}>Retry</Button>
          </div>
        ) : list.length === 0 ? (
          <p className="rounded-xl border border-dashed border-line p-6 text-center text-sm text-ink-muted" data-testid="plans-empty">
            {filter === 'all' ? 'No plans yet. Create the first plan to start a draft.' : 'No plans with this status.'}
          </p>
        ) : (
          <>
            <div className="hidden md:block" data-testid="plans-table">
              <Table aria-label="Plans">
                <TableHeader>
                  <TableRow>
                    <TableHead>Plan</TableHead><TableHead>Status</TableHead><TableHead>Current price</TableHead>
                    <TableHead>Order</TableHead><TableHead>Subscribers</TableHead><TableHead><span className="sr-only">Actions</span></TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {list.map((plan) => (
                    <TableRow key={plan.id} data-testid="plan-row" data-plan-id={plan.id}>
                      <TableCell>
                        <div className="font-semibold text-ink" id={`plan-name-t-${plan.id}`}>{plan.current_version?.name ?? plan.draft_version?.name ?? plan.internal_name}</div>
                        <div className="text-xs text-ink-muted">{plan.internal_name} · {plan.slug}</div>
                      </TableCell>
                      <TableCell><PlanBadges plan={plan} /></TableCell>
                      <TableCell><PriceCell plan={plan} /></TableCell>
                      <TableCell>{plan.display_order}</TableCell>
                      <TableCell data-testid="plan-subscribers">{subscribersText(plan.subscribers)}</TableCell>
                      <TableCell><RowActions plan={plan} onAction={openAction} canPublishNow={publishOn} nameId={`plan-name-t-${plan.id}`} /></TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            <ul className="space-y-3 md:hidden" data-testid="plans-cards">
              {list.map((plan) => (
                <li key={plan.id} className="space-y-2 rounded-xl border border-line bg-paper p-4" data-testid="plan-card" data-plan-id={plan.id}>
                  <div>
                    <p className="font-semibold text-ink" id={`plan-name-c-${plan.id}`}>{plan.current_version?.name ?? plan.draft_version?.name ?? plan.internal_name}</p>
                    <p className="text-xs text-ink-muted">{plan.internal_name} · {plan.slug}</p>
                  </div>
                  <PlanBadges plan={plan} />
                  <PriceCell plan={plan} />
                  <p className="text-xs text-ink-muted">Display order {plan.display_order} · Subscribers <span data-testid="plan-subscribers-mobile">{subscribersText(plan.subscribers)}</span></p>
                  <RowActions plan={plan} onAction={openAction} canPublishNow={publishOn} nameId={`plan-name-c-${plan.id}`} />
                </li>
              ))}
            </ul>
          </>
        )}

      {catalog.data && (
        <PlanEditorSheet
          catalog={catalog.data}
          plan={action?.kind === 'edit' ? action.plan : null}
          open={action?.kind === 'edit'}
          onClose={close}
          onCloseAutoFocus={onCloseAutoFocus}
          onPublish={(plan) => setAction({ kind: 'publish', plan })}
          canPublishNow={publishOn}
        />
      )}
      <PlanHistoryDialog plan={action?.kind === 'history' ? action.plan : null} catalog={catalog.data} onClose={close} onCloseAutoFocus={onCloseAutoFocus} />
      <PresentationDialog plan={action?.kind === 'present' ? action.plan : null} onClose={close} onCloseAutoFocus={onCloseAutoFocus} />

      <PlanReasonDialog
        open={action?.kind === 'publish'}
        testId="publish-dialog"
        onCloseAutoFocus={onCloseAutoFocus}
        title={`Publish ${target?.draft_version?.name ?? 'draft'}`}
        description="The draft becomes the plan's current published version and the previous one is superseded. Published versions cannot be edited."
        confirmLabel="Publish version"
        pending={mutations.publish.isPending}
        error={action?.kind === 'publish' ? error : null}
        blockedReason={!publishOn ? PUBLICATION_OFF_MESSAGE : publishIssues.length ? `Fix before publishing: ${publishIssues.join(' ')}` : null}
        onCancel={close}
        onConfirm={(reason) => target?.draft_version && void run(() => mutations.publish.mutateAsync({ id: target.id, versionId: target.draft_version!.id, reason }), 'Version published.')}
      >
        {target?.draft_version && (
          <div className="rounded-lg border border-line bg-counter p-3" data-testid="publish-summary">
            <p className="text-sm font-semibold text-ink">{target.draft_version.name} · {formatPrice(target.draft_version.price_minor)} per month</p>
            <p className="mb-1 mt-2 text-xs font-semibold uppercase tracking-wider text-ink-muted">{target.current_version ? `Changes from version ${target.current_version.version}` : 'First published version'}</p>
            {target.current_version && <DiffList lines={publishDiff} emptyText="No differences from the published version." />}
          </div>
        )}
      </PlanReasonDialog>

      <PlanReasonDialog
        open={action?.kind === 'archive'}
        testId="archive-dialog"
        onCloseAutoFocus={onCloseAutoFocus}
        title={`Archive ${target?.internal_name ?? 'plan'}`}
        description="Removes the plan from the public API and clears its recommended flag. Versions are kept and the plan can be restored."
        confirmLabel="Archive plan"
        destructive
        pending={mutations.archive.isPending}
        error={action?.kind === 'archive' ? error : null}
        onCancel={close}
        onConfirm={(reason) => target && void run(() => mutations.archive.mutateAsync({ id: target.id, reason }), 'Plan archived.')}
      />
      <PlanReasonDialog
        open={action?.kind === 'restore'}
        testId="restore-dialog"
        onCloseAutoFocus={onCloseAutoFocus}
        title={`Restore ${target?.internal_name ?? 'plan'}`}
        description="Brings the plan back as published (when it has a published version) or as a draft."
        confirmLabel="Restore plan"
        pending={mutations.restore.isPending}
        error={action?.kind === 'restore' ? error : null}
        onCancel={close}
        onConfirm={(reason) => target && void run(() => mutations.restore.mutateAsync({ id: target.id, reason }), 'Plan restored.')}
      />
      <PlanReasonDialog
        open={action?.kind === 'delete'}
        testId="delete-dialog"
        onCloseAutoFocus={onCloseAutoFocus}
        title={`Delete ${target?.internal_name ?? 'plan'}`}
        description="Deletes a plan that has never been published, with its draft. This cannot be undone."
        confirmLabel="Delete plan"
        destructive
        requireReason={false}
        pending={mutations.remove.isPending}
        error={action?.kind === 'delete' ? error : null}
        onCancel={close}
        onConfirm={() => target && void run(() => mutations.remove.mutateAsync(target.id), 'Plan deleted.')}
      />
    </div>
  );
}
