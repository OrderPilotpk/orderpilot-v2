import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { formatDistanceToNow } from 'date-fns';
import { AlertTriangle, CheckCircle2, ChevronDown, ChevronRight, Loader2, RefreshCw } from 'lucide-react';
import { toast } from 'sonner';
import { AdminHeader } from '../components/AdminHeader';
import { superAdminApi, type BusinessIssue } from '../../../api/superadmin.api';

/** How often the list refreshes by itself, so a restaurant's new problem shows up without anyone reloading. */
export const BUSINESS_ISSUES_REFRESH_MS = 30_000;

function ago(iso?: string | null): string {
  if (!iso) return '-';
  const date = new Date(iso);
  return Number.isNaN(date.getTime()) ? '-' : `${formatDistanceToNow(date)} ago`;
}

function IssueRow({ issue, onResolve, resolving }: { issue: BusinessIssue; onResolve?: (id: string) => void; resolving?: boolean }) {
  const [open, setOpen] = useState(false);

  return (
    <li className="px-4 py-3">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <Link to={`/admin/businesses/${issue.business_id}`} className="inline-flex min-h-11 items-center sm:min-h-0 font-semibold text-ink hover:text-accent hover:underline">
              {issue.business_name}
            </Link>
            {issue.occurrences > 1 && (
              <span className="rounded-full border border-warning/20 bg-warning-soft px-2 py-0.5 text-xs font-semibold text-warning">{issue.occurrences} times</span>
            )}
          </div>
          <p className="mt-0.5 text-sm text-ink">{issue.title}</p>
          <p className="mt-0.5 text-xs text-ink-muted">
            {issue.resolved_at ? `Fixed ${ago(issue.resolved_at)}${issue.resolved_by === 'auto' ? ' (the bot answered again)' : ''}` : `Last seen ${ago(issue.last_seen_at)}`}
            {' · '}first seen {ago(issue.first_seen_at)}
          </p>
          {issue.technical_detail && (
            <button
              type="button"
              onClick={() => setOpen((v) => !v)}
              aria-expanded={open}
              className="mt-1 inline-flex min-h-11 items-center gap-1 text-sm font-medium text-accent sm:min-h-0"
            >
              {open ? <ChevronDown className="h-3 w-3" /> : <ChevronRight className="h-3 w-3" />}
              Technical detail
            </button>
          )}
          {open && issue.technical_detail && (
            <pre className="mt-1 max-w-full overflow-x-auto whitespace-pre-wrap break-words rounded-md bg-counter p-2 text-xs text-ink">
              {issue.technical_detail}
            </pre>
          )}
        </div>
        {onResolve && issue.resolvable && (
          <button
            type="button"
            disabled={resolving}
            onClick={() => onResolve(issue.id)}
            className="inline-flex min-h-11 shrink-0 items-center rounded-lg border border-line-strong bg-paper px-3 text-sm font-medium text-ink hover:bg-counter disabled:opacity-50 sm:min-h-9"
          >
            Mark fixed
          </button>
        )}
      </div>
    </li>
  );
}

export function BusinessIssuesPage() {
  const queryClient = useQueryClient();
  const query = useQuery({
    queryKey: ['admin-business-issues'],
    queryFn: superAdminApi.getBusinessIssues,
    refetchInterval: BUSINESS_ISSUES_REFRESH_MS,
    refetchOnWindowFocus: true,
  });

  const resolve = useMutation({
    mutationFn: superAdminApi.resolveBusinessIssue,
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ['admin-business-issues'] });
      void queryClient.invalidateQueries({ queryKey: ['admin-notifications'] });
    },
    onError: () => toast.error('Could not mark it fixed. Try again.'),
  });

  const data = query.data;

  return (
    <div className="space-y-5">
      <AdminHeader
        title="Business issues"
        subtitle="Which business has which problem right now. Businesses only see a general message; the real reason is here."
        primaryAction={
          <button
            type="button"
            onClick={() => void query.refetch()}
            className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-line-strong bg-paper px-4 text-sm font-medium text-ink hover:bg-counter sm:min-h-10"
          >
            <RefreshCw className={`h-4 w-4 ${query.isRefetching ? 'animate-spin' : ''}`} aria-hidden="true" /> Refresh
          </button>
        }
      />

      {query.isLoading && (
        <div role="status" className="flex items-center gap-2 text-sm text-ink-muted">
          <Loader2 className="h-4 w-4 animate-spin" /> Loading…
        </div>
      )}

      {query.isError && (
        <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-ink">Could not load the issues. Retrying every 30 seconds.</div>
      )}

      {data && (
        <>
          <div
            className={`flex items-center gap-3 rounded-xl border p-4 ${
              data.open_count > 0 ? 'border-warning/30 bg-warning-soft text-ink' : 'border-line bg-paper text-ink'
            }`}
          >
            {data.open_count > 0 ? <AlertTriangle className="h-5 w-5 text-warning" aria-hidden="true" /> : <CheckCircle2 className="h-5 w-5 text-success" aria-hidden="true" />}
            <p className="text-sm font-semibold">
              {data.open_count > 0
                ? `${data.open_count} open issue${data.open_count === 1 ? '' : 's'} across ${data.businesses_affected} restaurant${data.businesses_affected === 1 ? '' : 's'}`
                : 'No restaurant has a known problem right now.'}
            </p>
          </div>

          {data.open_count > 0 && (
            <section className="rounded-xl border border-line bg-paper">
              <h2 className="border-b border-line px-4 py-2.5 text-sm font-semibold text-ink">Open</h2>
              <ul className="divide-y divide-line">
                {data.open.map((issue) => (
                  <IssueRow key={issue.id} issue={issue} onResolve={(id) => resolve.mutate(id)} resolving={resolve.isPending} />
                ))}
              </ul>
            </section>
          )}

          {data.recently_resolved.length > 0 && (
            <section className="rounded-xl border border-line bg-paper">
              <h2 className="border-b border-line px-4 py-2.5 text-sm font-semibold text-ink">Fixed in the last 7 days</h2>
              <ul className="divide-y divide-line">
                {data.recently_resolved.map((issue) => (
                  <IssueRow key={issue.id} issue={issue} />
                ))}
              </ul>
            </section>
          )}
        </>
      )}
    </div>
  );
}
