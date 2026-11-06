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
            <Link to={`/admin/businesses/${issue.business_id}`} className="font-semibold text-brand-navy hover:underline">
              {issue.business_name}
            </Link>
            {issue.occurrences > 1 && (
              <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">{issue.occurrences} times</span>
            )}
          </div>
          <p className="mt-0.5 text-sm text-brand-slate">{issue.title}</p>
          <p className="mt-0.5 text-xs text-brand-muted">
            {issue.resolved_at ? `Fixed ${ago(issue.resolved_at)}${issue.resolved_by === 'auto' ? ' (the bot answered again)' : ''}` : `Last seen ${ago(issue.last_seen_at)}`}
            {' · '}first seen {ago(issue.first_seen_at)}
          </p>
          {issue.technical_detail && (
            <button
              type="button"
              onClick={() => setOpen((v) => !v)}
              className="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-brand-primary"
            >
              {open ? <ChevronDown className="h-3 w-3" /> : <ChevronRight className="h-3 w-3" />}
              Technical detail
            </button>
          )}
          {open && issue.technical_detail && (
            <pre className="mt-1 max-w-full overflow-x-auto whitespace-pre-wrap break-words rounded-md bg-slate-50 p-2 text-[11px] text-slate-700">
              {issue.technical_detail}
            </pre>
          )}
        </div>
        {onResolve && issue.resolvable && (
          <button
            type="button"
            disabled={resolving}
            onClick={() => onResolve(issue.id)}
            className="shrink-0 rounded-md border border-brand-border px-2.5 py-1 text-xs font-semibold text-brand-slate hover:bg-brand-bg disabled:opacity-50"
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
        title="Business Issues"
        subtitle="Which restaurant has which problem right now. Restaurants only see a generic message; the real reason is here."
        primaryAction={
          <button
            type="button"
            onClick={() => void query.refetch()}
            className="inline-flex items-center gap-1.5 rounded-lg border border-brand-border px-3 py-1.5 text-xs font-semibold text-brand-slate hover:bg-brand-bg"
          >
            <RefreshCw className={`h-3.5 w-3.5 ${query.isRefetching ? 'animate-spin' : ''}`} /> Refresh
          </button>
        }
      />

      {query.isLoading && (
        <div className="flex items-center gap-2 text-sm text-brand-muted">
          <Loader2 className="h-4 w-4 animate-spin" /> Loading…
        </div>
      )}

      {query.isError && (
        <div className="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">Could not load the issues. Retrying every 30 seconds.</div>
      )}

      {data && (
        <>
          <div
            className={`flex items-center gap-3 rounded-xl border p-4 ${
              data.open_count > 0 ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-emerald-200 bg-emerald-50 text-emerald-900'
            }`}
          >
            {data.open_count > 0 ? <AlertTriangle className="h-5 w-5" /> : <CheckCircle2 className="h-5 w-5" />}
            <p className="text-sm font-semibold">
              {data.open_count > 0
                ? `${data.open_count} open issue${data.open_count === 1 ? '' : 's'} across ${data.businesses_affected} restaurant${data.businesses_affected === 1 ? '' : 's'}`
                : 'No restaurant has a known problem right now.'}
            </p>
          </div>

          {data.open_count > 0 && (
            <section className="rounded-xl border border-brand-border bg-white">
              <h2 className="border-b border-brand-border px-4 py-2.5 text-sm font-bold text-brand-navy">Open</h2>
              <ul className="divide-y divide-brand-border/60">
                {data.open.map((issue) => (
                  <IssueRow key={issue.id} issue={issue} onResolve={(id) => resolve.mutate(id)} resolving={resolve.isPending} />
                ))}
              </ul>
            </section>
          )}

          {data.recently_resolved.length > 0 && (
            <section className="rounded-xl border border-brand-border bg-white">
              <h2 className="border-b border-brand-border px-4 py-2.5 text-sm font-bold text-brand-navy">Fixed in the last 7 days</h2>
              <ul className="divide-y divide-brand-border/60">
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
