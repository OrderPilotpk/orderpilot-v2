import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { superAdminApi, type EmailLogPage as EmailLogData } from '../../../api/superadmin.api';

const STATUS_STYLE: Record<string, string> = {
  sent: 'bg-accent-soft text-accent border-accent/30',
  failed: 'bg-danger-soft text-danger border-danger/30',
  hard_bounce: 'bg-danger-soft text-danger border-danger/30',
  blocked: 'bg-danger-soft text-danger border-danger/30',
  spam: 'bg-danger-soft text-danger border-danger/30',
  invalid: 'bg-danger-soft text-danger border-danger/30',
  soft_bounce: 'bg-warning-soft text-warning border-warning/30',
  unsubscribed: 'bg-warning-soft text-warning border-warning/30',
};

/** Read-only e-mail log: which mail went to which address, and whether it left. Never a body, link or code. */
export function EmailLogPage() {
  const [status, setStatus] = useState<'' | 'sent' | 'problem'>('');
  const [email, setEmail] = useState('');
  const [page, setPage] = useState(1);
  const q = useQuery({
    queryKey: ['superadmin-email-log', status, email, page],
    queryFn: () => superAdminApi.getEmailLog({ status, email, page }),
    staleTime: 15_000,
    refetchOnWindowFocus: false,
  });
  const data: EmailLogData | undefined = q.data;

  return (
    <div className="space-y-4" data-testid="email-log-page">
      <div>
        <h1 className="text-2xl font-bold tracking-tight text-ink">Email log</h1>
        <p className="text-sm text-ink-muted mt-1">
          Every email OrderPilot sent or failed to send, and what Brevo told us afterwards (bounced, blocked, spam complaint, unsubscribed). It shows the address, the subject and the result, never the message, link or code.
          Lines are kept for {data?.retention_days ?? 90} days.
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <div role="group" aria-label="Result" className="inline-flex rounded-lg border border-line p-0.5">
          {([['', 'All'], ['sent', 'Sent'], ['problem', 'Problems']] as const).map(([value, label]) => (
            <button key={value} type="button" aria-pressed={status === value} onClick={() => { setStatus(value); setPage(1); }}
              className={`rounded-lg px-3 py-1.5 text-sm font-medium ${status === value ? 'bg-slate-900 text-white' : 'text-ink-muted hover:bg-counter'}`}>{label}</button>
          ))}
        </div>
        <input type="search" value={email} onChange={(e) => { setEmail(e.target.value); setPage(1); }} placeholder="Search an email address"
          aria-label="Search an email address" className="min-h-10 w-64 max-w-full rounded-lg border border-line bg-paper px-3 text-sm text-ink" />
      </div>

      {q.isLoading && <p className="text-sm text-ink-muted">Loading…</p>}
      {q.isError && <p className="text-sm text-danger" role="alert">The email log could not be loaded.</p>}
      {data && data.items.length === 0 && <p className="text-sm text-ink-muted" data-testid="email-log-empty">No emails match.</p>}
      {data && data.items.length > 0 && (
        <div className="overflow-x-auto rounded-xl border border-line bg-paper">
          <table className="w-full text-left text-sm">
            <thead className="text-xs uppercase tracking-wider text-ink-muted">
              <tr><th className="px-3 py-2">When</th><th className="px-3 py-2">To</th><th className="px-3 py-2">Mail</th><th className="px-3 py-2">Subject</th><th className="px-3 py-2">Result</th></tr>
            </thead>
            <tbody>
              {data.items.map((row) => (
                <tr key={row.id} className="border-t border-line align-top" data-testid="email-log-row">
                  <td className="px-3 py-2 whitespace-nowrap text-ink-muted">{row.created_at ? new Date(row.created_at).toLocaleString('en-PK') : ''}</td>
                  <td className="px-3 py-2 break-all">{row.to_email}</td>
                  <td className="px-3 py-2">{row.mailable}</td>
                  <td className="px-3 py-2">{row.subject ?? ''}</td>
                  <td className="px-3 py-2">
                    <span className={`inline-block rounded-full border px-2 py-0.5 text-xs font-semibold ${STATUS_STYLE[row.status] ?? 'border-line'}`}>{row.status}</span>
                    {row.error && <div className="mt-1 text-xs text-danger break-words">{row.error}</div>}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {data && data.last_page > 1 && (
        <div className="flex items-center gap-3 text-sm">
          <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)} className="rounded-lg border border-line px-3 py-1.5 disabled:opacity-40">Previous</button>
          <span className="text-ink-muted">Page {data.page} of {data.last_page} ({data.total} emails)</span>
          <button type="button" disabled={page >= data.last_page} onClick={() => setPage(page + 1)} className="rounded-lg border border-line px-3 py-1.5 disabled:opacity-40">Next</button>
        </div>
      )}
    </div>
  );
}
