import { useState } from 'react';
import { ChevronDown } from 'lucide-react';
import { useQuery } from '@tanstack/react-query';
import { tableBillsApi, type OpenTableSession } from '../../api/tableRequests.api';
import { Button } from '../../components/ui/button';
import { useWorkspaceStore } from '../../store/workspace.store';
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

const COLLAPSED_KEY = 'op:open-tables-collapsed';

function TableCard({ session, onBill }: { session: OpenTableSession; onBill: () => void }) {
  const blocked = session.blockers.length > 0;
  const ready = session.canSettleAndClose && !blocked;
  const allPaid = ready && session.amountDue <= 0;

  return (
    <li className="flex flex-col gap-1.5 rounded-xl border border-line bg-paper p-3" data-testid="open-table-row">
      <div className="flex items-start justify-between gap-2">
        <span className="text-xl font-bold tabular-nums text-ink">Table {session.tableNumber}</span>
        <Button className="min-h-11 shrink-0" variant={ready ? 'default' : 'outline'} onClick={onBill} aria-label={`Bill for Table ${session.tableNumber}`}>
          Bill
        </Button>
      </div>
      {(session.pendingRequests.callWaiter || session.pendingRequests.requestBill || ready) && (
        <div className="flex flex-wrap gap-1">
          {session.pendingRequests.callWaiter && <Badge tone="warning">Waiter called</Badge>}
          {session.pendingRequests.requestBill && <Badge tone="warning">Bill requested</Badge>}
          {ready && <Badge tone="success">Ready to close</Badge>}
        </div>
      )}
      <p className="text-sm tabular-nums text-ink-muted">
        <span>{session.orderCount} {session.orderCount === 1 ? 'order' : 'orders'}</span> · <span>{timeAgo(session.lastActivityAt)}</span>
      </p>
      <p className="text-sm tabular-nums text-ink-muted">
        <span>Total {money(session.tableTotal)}</span> · <span>Paid {money(session.amountPaid)}</span>
      </p>
      <p className="text-base font-bold tabular-nums text-ink">Due {money(session.amountDue)}</p>
      {allPaid && <p className="text-sm font-medium text-success">{session.tableTotal <= 0 ? 'Nothing to collect: close table.' : 'All paid: close table.'}</p>}
      {blocked && <p className="line-clamp-2 text-sm font-medium text-warning">{blockerCopy(session.blockers[0])}</p>}
    </li>
  );
}

/** The open tables, per restaurant. The Orders page reads the same query to wait for its first answer before drawing the board. */
export const openTablesQuery = (businessId: string | undefined) => ({ queryKey: ['open-table-sessions', businessId], queryFn: tableBillsApi.listOpen });

/**
 * Every table that is open right now, so staff can collect payment and close a table at any time, whether or not the guest pressed
 * Request Bill. Compact cards in a grid (not one tall row per table), scrolls inside itself when many tables are open, and can be
 * folded away. Polls every 5 seconds, like the requests panel.
 */
export function OpenTablesPanel() {
  const [billSessionId, setBillSessionId] = useState<string | null>(null);
  const [collapsed, setCollapsed] = useState(() => {
    try {
      return window.localStorage.getItem(COLLAPSED_KEY) === '1';
    } catch {
      return false;
    }
  });
  const businessId = useWorkspaceStore((s) => s.currentWorkspace?.id);
  const query = useQuery({ ...openTablesQuery(businessId), refetchInterval: 5000 });
  const sessions = query.data ?? [];
  const readyCount = sessions.filter((session) => session.canSettleAndClose && session.blockers.length === 0).length;

  function toggle() {
    setCollapsed((current) => {
      const next = !current;
      try {
        window.localStorage.setItem(COLLAPSED_KEY, next ? '1' : '0');
      } catch {
        // not remembered: it simply opens again next time
      }
      return next;
    });
  }

  return (
    <section className="rounded-xl border border-line bg-paper" aria-labelledby="open-tables-title" data-testid="open-tables">
      <button
        aria-controls="open-tables-body"
        aria-expanded={!collapsed}
        className="flex min-h-12 w-full items-center justify-between gap-3 px-4 py-2 text-left"
        onClick={toggle}
        type="button"
      >
        <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
          <h2 id="open-tables-title" className="text-base font-semibold text-ink">Open tables</h2>
          {sessions.length > 0 && (
            <span className="rounded-md bg-counter px-2 py-0.5 text-sm font-semibold tabular-nums text-ink" aria-label={`${sessions.length} open`}>
              {sessions.length}
            </span>
          )}
          {readyCount > 0 && <span className="text-sm font-medium text-success">{readyCount} ready to close</span>}
        </span>
        <ChevronDown aria-hidden="true" className={`size-5 shrink-0 text-ink-muted transition-transform ${collapsed ? '-rotate-90' : ''}`} />
      </button>

      <div className={collapsed ? 'hidden' : 'border-t border-line'} id="open-tables-body">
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
          <ul className="grid max-h-[26rem] gap-3 overflow-y-auto p-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
            {sessions.map((session) => (
              <TableCard key={session.id} session={session} onBill={() => setBillSessionId(session.id)} />
            ))}
          </ul>
        )}
      </div>

      <TableBillDialog sessionId={billSessionId} open={Boolean(billSessionId)} onClose={() => setBillSessionId(null)} />
    </section>
  );
}
