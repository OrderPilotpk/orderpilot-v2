import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { tableBillsApi, type OpenTableSession } from '../../api/tableRequests.api';
import { Button } from '../../components/ui/button';
import { TableBillDialog, blockerCopy } from './TableBillDialog';

const money = (value: number) => `Rs. ${Math.round(value).toLocaleString('en-PK')}`;

const timeAgo = (dateString?: string | null) => {
  if (!dateString) return 'No activity yet';
  const diffSec = Math.floor((Date.now() - new Date(dateString).getTime()) / 1000);
  if (diffSec < 45) return 'Just now';
  const diffMin = Math.floor(diffSec / 60);
  if (diffMin < 60) return `${Math.max(1, diffMin)} min ago`;
  const diffHr = Math.floor(diffMin / 60);
  return diffHr < 24 ? `${diffHr} hr ago` : `${Math.floor(diffHr / 24)} d ago`;
};

function Badge({ children, tone }: { children: string; tone: 'warning' | 'success' }) {
  const color = tone === 'warning' ? 'bg-warning-soft text-warning' : 'bg-success-soft text-success';
  return <span className={`rounded-md px-2 py-0.5 text-sm font-semibold ${color}`}>{children}</span>;
}

function TableRow({ session, onBill }: { session: OpenTableSession; onBill: () => void }) {
  const blocked = session.blockers.length > 0;
  const ready = session.canSettleAndClose && !blocked;
  const allPaid = ready && session.amountDue <= 0;

  return (
    <li className="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between" data-testid="open-table-row">
      <div className="min-w-0 space-y-1">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-2xl font-bold tabular-nums text-ink">Table {session.tableNumber}</span>
          {session.pendingRequests.callWaiter && <Badge tone="warning">Waiter called</Badge>}
          {session.pendingRequests.requestBill && <Badge tone="warning">Bill requested</Badge>}
          {ready && <Badge tone="success">Ready to close</Badge>}
        </div>
        <p className="text-sm text-ink-muted tabular-nums">
          {session.orderCount} {session.orderCount === 1 ? 'order' : 'orders'} · Total {money(session.tableTotal)} · Paid {money(session.amountPaid)} ·{' '}
          <strong className="font-semibold text-ink">Due {money(session.amountDue)}</strong> · Last activity {timeAgo(session.lastActivityAt)}
        </p>
        {allPaid && <p className="text-sm font-medium text-success">All paid: close table.</p>}
        {blocked && <p className="text-sm font-medium text-warning">{blockerCopy(session.blockers[0])}</p>}
      </div>
      <Button className="min-h-11 shrink-0" variant={ready ? 'default' : 'outline'} onClick={onBill} aria-label={`Bill for Table ${session.tableNumber}`}>
        Bill
      </Button>
    </li>
  );
}

/**
 * Every table that is open right now, so staff can collect payment and close a table at any time, whether or not the guest pressed
 * Request Bill. Polls every 5 seconds, like the requests panel.
 */
export function OpenTablesPanel() {
  const [billSessionId, setBillSessionId] = useState<string | null>(null);
  const query = useQuery({ queryKey: ['open-table-sessions'], queryFn: tableBillsApi.listOpen, refetchInterval: 5000 });
  const sessions = query.data ?? [];

  return (
    <section className="rounded-xl border border-line bg-paper" aria-labelledby="open-tables-title" data-testid="open-tables">
      <div className="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
        <h2 id="open-tables-title" className="text-base font-semibold text-ink">Open tables</h2>
        {sessions.length > 0 && (
          <span className="rounded-md bg-counter px-2 py-0.5 text-sm font-semibold tabular-nums text-ink" aria-label={`${sessions.length} open`}>
            {sessions.length}
          </span>
        )}
      </div>

      {query.isLoading ? (
        <p className="px-4 py-3 text-sm text-ink-muted">Loading open tables…</p>
      ) : query.isError ? (
        <div className="flex flex-wrap items-center gap-3 px-4 py-3" role="alert">
          <p className="text-sm text-danger">Could not load open tables.</p>
          <Button variant="outline" className="min-h-11" onClick={() => void query.refetch()}>Try again</Button>
        </div>
      ) : sessions.length === 0 ? (
        <p className="px-4 py-3 text-sm text-ink-muted">No tables are open right now.</p>
      ) : (
        <ul className="divide-y divide-line">
          {sessions.map((session) => (
            <TableRow key={session.id} session={session} onBill={() => setBillSessionId(session.id)} />
          ))}
        </ul>
      )}

      <TableBillDialog sessionId={billSessionId} open={Boolean(billSessionId)} onClose={() => setBillSessionId(null)} />
    </section>
  );
}
