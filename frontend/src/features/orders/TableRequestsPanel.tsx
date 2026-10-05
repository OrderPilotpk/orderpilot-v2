import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { BellRing, ReceiptText } from 'lucide-react';
import { tableRequestsApi, type TableServiceRequest } from '../../api/tableRequests.api';
import { Button } from '../../components/ui/button';

const label = (request: TableServiceRequest) => request.type === 'call_waiter' ? (request.status === 'acknowledged' ? 'Staff is on the way' : 'Waiter requested') : (request.status === 'acknowledged' ? 'Bill request acknowledged' : 'Bill requested');
const reason = (value?: string | null) => value ? value.replace('_', ' / ') : null;

export function TableRequestsPanel() {
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: ['table-service-requests'], queryFn: tableRequestsApi.list, refetchInterval: 5000 });
  const invalidate = () => queryClient.invalidateQueries({ queryKey: ['table-service-requests'] });
  const acknowledge = useMutation({ mutationFn: tableRequestsApi.acknowledge, onSuccess: invalidate });
  const resolve = useMutation({ mutationFn: tableRequestsApi.resolve, onSuccess: invalidate });
  if (!query.data?.length) return null;
  return <section className="rounded-2xl border border-amber-200 bg-amber-50/50 p-4 sm:p-5">
    <div className="mb-3 flex items-center gap-2"><BellRing className="h-5 w-5 text-amber-700" /><h2 className="font-bold text-slate-900">Table Requests</h2><span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">{query.data.length}</span></div>
    <div className="grid gap-3 lg:grid-cols-2">{query.data.map((request) => <article key={request.id} className="rounded-xl border border-amber-200 bg-white p-3.5 shadow-sm"><div className="flex items-start justify-between gap-3"><div><p className="text-xs font-bold tracking-wide text-slate-500">TABLE {request.tableNumber}</p><p className="mt-1 font-semibold text-slate-900">{label(request)}</p>{reason(request.reason) && <p className="mt-1 text-sm text-slate-600">{reason(request.reason)}</p>}<p className="mt-1 text-xs text-slate-500">{request.requestedAt ? new Date(request.requestedAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : 'Just now'}</p></div>{request.type === 'request_bill' ? <ReceiptText className="h-5 w-5 text-amber-700" /> : <BellRing className="h-5 w-5 text-amber-700" />}</div><div className="mt-3 flex gap-2">{request.status === 'requested' && <Button size="sm" disabled={acknowledge.isPending} onClick={() => acknowledge.mutate(request.id)}>Acknowledge</Button>}<Button size="sm" variant="outline" disabled={resolve.isPending} onClick={() => resolve.mutate(request.id)}>Resolve</Button></div></article>)}</div>
  </section>;
}
