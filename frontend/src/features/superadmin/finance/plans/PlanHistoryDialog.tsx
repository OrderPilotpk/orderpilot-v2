import { Badge } from '../../../../components/ui/badge';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { formatInZone } from '../../../../lib/billingDisplay';
import { usePlan } from './planApi';
import { describeDiff, diffVersions, formatPrice } from './planLogic';
import type { Plan, PlanCatalog, PlanVersion } from './planTypes';

const STATUS_LABEL: Record<PlanVersion['status'], string> = { published: 'Published', superseded: 'Superseded', draft: 'Draft' };
const STATUS_VARIANT: Record<PlanVersion['status'], 'success' | 'neutral' | 'warning'> = { published: 'success', superseded: 'neutral', draft: 'warning' };

/** The lines that changed between a version and the one before it (shared by history and the publish dialog). */
export function DiffList({ lines, emptyText }: { lines: string[]; emptyText: string }) {
  if (lines.length === 0) return <p className="text-xs text-ink-muted">{emptyText}</p>;
  return <ul className="list-disc space-y-0.5 pl-5 text-sm text-ink">{lines.map((line) => <li key={line}>{line}</li>)}</ul>;
}

/** Version history of one plan (`GET /subscription-plans/{plan}` -> versions, newest first) with a readable diff against the previous version. */
export function PlanHistoryDialog({ plan, catalog, onClose, onCloseAutoFocus }: { plan: Plan | null; catalog?: PlanCatalog; onClose: () => void; onCloseAutoFocus?: (event: Event) => void }) {
  const query = usePlan(plan?.id ?? null);
  const versions = query.data?.versions ?? [];
  return (
    <Dialog open={!!plan} onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl" data-testid="plan-history" onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>Version history{plan ? `: ${plan.internal_name}` : ''}</DialogTitle>
          <DialogDescription>Published versions never change. Each entry shows what changed from the version before it.</DialogDescription>
        </DialogHeader>
        {query.isLoading && <p role="status" className="p-4 text-sm text-ink-muted">Loading history…</p>}
        {query.isError && <p role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger">The history could not be loaded.</p>}
        {!query.isLoading && !query.isError && versions.length === 0 && <p className="text-sm text-ink-muted" data-testid="history-empty">No versions yet.</p>}
        <ol className="space-y-3">
          {versions.map((version, index) => {
            const previous = versions[index + 1] ?? null;
            const lines = describeDiff(diffVersions(previous, version, catalog));
            return (
              <li key={version.id} className="rounded-xl border border-line p-3" data-testid="history-item" data-version={version.version}>
                <div className="flex flex-wrap items-center gap-2">
                  <span className="text-sm font-semibold text-ink">Version {version.version}</span>
                  <Badge variant={STATUS_VARIANT[version.status]}>{STATUS_LABEL[version.status]}</Badge>
                  <span className="text-sm text-ink-muted">{version.name} · {formatPrice(version.price_minor)} per month</span>
                </div>
                <p className="mt-1 text-xs text-ink-muted">
                  {version.published_at ? `Published ${formatInZone(version.published_at, null)}` : 'Not published'}
                  {version.change_reason ? ` · Reason: ${version.change_reason}` : ''}
                  {` · Subscribers: ${version.subscribers == null ? '—' : version.subscribers}`}
                </p>
                <div className="mt-2">
                  <p className="mb-1 text-xs font-semibold uppercase tracking-wider text-ink-muted">{previous ? `Changes since version ${previous.version}` : 'First version'}</p>
                  {previous ? <DiffList lines={lines} emptyText="No differences in price, features or limits." /> : null}
                </div>
              </li>
            );
          })}
        </ol>
      </DialogContent>
    </Dialog>
  );
}
