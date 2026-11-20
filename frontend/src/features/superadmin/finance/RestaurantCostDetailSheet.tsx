import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { AlertTriangle, ArrowUpRight, Building2, RefreshCw } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { Skeleton } from '../../../components/ui/skeleton';
import { adminAiApi, type AdminBusinessRow } from '../ai/api/adminAiApi';
import { displayMoney } from '../ai/api/adminAiViewModels';

interface RestaurantCostDetailSheetProps {
  business: AdminBusinessRow | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  periodLabel: string;
  dateFrom?: string;
  dateTo?: string;
}

/** One cost segment as the server reported it: PKR when converted, authoritative USD with a pending note otherwise, a dash when unknown. */
function renderSegmentCost(segment?: any) {
  if (!segment) return { headline: '—', secondary: null as string | null, isPending: false };
  if ('amount' in segment) return { headline: displayMoney(segment), secondary: null, isPending: false };
  const hasUnconverted = (segment.pkr_unconverted_call_count ?? 0) > 0;
  if (!segment.pkr && hasUnconverted) {
    return { headline: displayMoney(segment.usd), secondary: `PKR conversion pending for ${segment.pkr_unconverted_call_count} call(s)`, isPending: true };
  }
  return { headline: displayMoney(segment.pkr), secondary: segment.usd ? `USD ${displayMoney(segment.usd)}` : null, isPending: false };
}

/** A restaurant's AI provider cost for the selected period: three figures, then its recent calls. */
export function RestaurantCostDetailSheet({ business, open, onOpenChange, periodLabel, dateFrom, dateTo }: RestaurantCostDetailSheetProps) {
  const navigate = useNavigate();

  const diagnosticsQuery = useQuery({
    queryKey: ['admin-restaurant-cost-diagnostics', business?.id, dateFrom, dateTo],
    queryFn: () => adminAiApi.getDiagnostics({ business_id: business?.id, date_from: dateFrom, date_to: dateTo, per_page: 10 }),
    enabled: open && !!business?.id,
  });

  if (!business) return null;

  const unresolvedCalls = business.unresolved_cost_calls ?? 0;
  const unconvertedPkrCalls = business.pkr_unconverted_call_count ?? 0;
  const managedRender = renderSegmentCost(business.provider_costs?.managed ?? null);
  const byokRender = renderSegmentCost(business.provider_costs?.byok ?? null);
  const calls = diagnosticsQuery.data?.data ?? [];

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="w-full overflow-y-auto border-l border-slate-200 bg-white p-0 sm:max-w-md">
        <div className="border-b border-slate-200 p-5">
          <SheetHeader className="space-y-1 text-left">
            <div className="flex items-center justify-between gap-2 pr-6">
              <SheetTitle className="flex items-center gap-2 text-base font-bold text-slate-900">
                <Building2 className="h-4 w-4 text-slate-500" />
                {business.name}
              </SheetTitle>
              <Badge
                variant="outline"
                className={business.provider_mode === 'business_api' ? 'border-purple-200 bg-purple-50 text-purple-700' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}
              >
                Current Config: {business.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
              </Badge>
            </div>
            <SheetDescription className="text-xs text-slate-500">
              AI provider cost for {periodLabel}. Each call is costed under the mode it ran in, not today&apos;s setting.
            </SheetDescription>
          </SheetHeader>
        </div>

        <div className="space-y-4 p-5">
          <dl className="grid grid-cols-3 gap-2 text-xs" data-testid="cost-detail-figures">
            <div className="rounded-lg border border-emerald-200 bg-emerald-50/40 p-2.5">
              <dt className="text-[10px] font-semibold uppercase tracking-wider text-emerald-700">OrderPilot expense</dt>
              <dd className="mt-1 text-sm font-bold text-emerald-950">{managedRender.headline}</dd>
              {managedRender.secondary && <dd className={`mt-0.5 text-[10px] ${managedRender.isPending ? 'font-medium text-amber-700' : 'text-emerald-700'}`}>{managedRender.secondary}</dd>}
            </div>
            <div className="rounded-lg border border-purple-200 bg-purple-50/40 p-2.5">
              <dt className="text-[10px] font-semibold uppercase tracking-wider text-purple-700">Customer-key usage</dt>
              <dd className="mt-1 text-sm font-bold text-purple-950">{byokRender.headline}</dd>
              <dd className={`mt-0.5 text-[10px] ${byokRender.isPending ? 'font-medium text-amber-700' : 'text-purple-700'}`}>{byokRender.secondary ?? "Not OrderPilot's cost"}</dd>
            </div>
            <div className="rounded-lg border border-slate-200 p-2.5">
              <dt className="text-[10px] font-semibold uppercase tracking-wider text-slate-500">Activity</dt>
              <dd className="mt-1 text-sm font-bold text-slate-900">{business.calls.toLocaleString()} calls</dd>
              <dd className="mt-0.5 text-[10px] text-slate-500">{business.tokens.toLocaleString()} tokens</dd>
            </div>
          </dl>

          {unconvertedPkrCalls > 0 && (
            <p className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50/80 p-2.5 text-xs text-amber-900">
              <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-600" />
              <span><strong>{unconvertedPkrCalls} call(s)</strong> have calculated USD cost but pending PKR conversion. Authoritative USD is shown.</span>
            </p>
          )}
          {unresolvedCalls > 0 && (
            <p className="flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50/70 p-2.5 text-xs text-rose-800">
              <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-rose-600" />
              <span><strong>{unresolvedCalls} calls</strong> with uncalculated or incomplete cost metering. They are not priced at Rs 0.</span>
            </p>
          )}

          <section aria-label="Recent provider calls" className="space-y-2">
            <div className="flex items-center justify-between">
              <h4 className="text-xs font-bold uppercase tracking-wider text-slate-700">Recent provider calls</h4>
              <Button variant="ghost" size="sm" onClick={() => diagnosticsQuery.refetch()} className="h-7 text-[11px] text-slate-500 hover:text-slate-900">
                <RefreshCw className={`mr-1 h-3 w-3 ${diagnosticsQuery.isFetching ? 'animate-spin' : ''}`} />
                Refresh
              </Button>
            </div>

            {diagnosticsQuery.isLoading ? (
              <div className="space-y-1.5">{[1, 2, 3].map((i) => <Skeleton key={i} className="h-10 w-full rounded-lg" />)}</div>
            ) : diagnosticsQuery.isError ? (
              <p className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-center text-xs text-rose-700">Unable to load recent provider calls for this restaurant.</p>
            ) : calls.length === 0 ? (
              <p className="rounded-lg border border-dashed border-slate-200 p-3 text-center text-xs text-slate-500" data-testid="cost-detail-no-calls">No calls in this period.</p>
            ) : (
              <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                {calls.map((call) => {
                  const isManaged = call.provider_mode === 'managed';
                  const costPkr = call.provider_cost_pkr;
                  return (
                    <li key={call.id} className="space-y-0.5 px-3 py-2 text-xs">
                      <div className="flex items-center justify-between gap-2">
                        <span className="flex items-center gap-1.5">
                          <Badge variant="outline" className={isManaged ? 'border-emerald-200 bg-emerald-50 px-1 py-0 text-[10px] font-semibold text-emerald-700' : 'border-purple-200 bg-purple-50 px-1 py-0 text-[10px] font-semibold text-purple-700'}>
                            {isManaged ? 'Managed' : 'BYOK'}
                          </Badge>
                          <span className="font-mono text-[11px] text-slate-700">{call.actual_model || call.requested_model}</span>
                        </span>
                        <span className="text-right font-semibold text-slate-900">
                          {call.cost_status === 'calculated' && costPkr ? (
                            displayMoney(costPkr)
                          ) : call.cost_status === 'calculated' && call.provider_cost_usd ? (
                            <>{displayMoney(call.provider_cost_usd)} <span className="text-[10px] font-medium text-amber-700">PKR pending</span></>
                          ) : (
                            <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[10px] font-medium text-amber-700">{call.cost_status || 'Unresolved'}</Badge>
                          )}
                        </span>
                      </div>
                      <div className="flex items-center gap-3 text-[11px] text-slate-500">
                        <span>{new Date(call.timestamp).toLocaleString()}</span>
                        <span>{call.token_summary ? (call.token_summary.input + call.token_summary.output).toLocaleString() : '—'} tokens</span>
                        {call.latency_ms !== null && <span>{call.latency_ms} ms</span>}
                        {call.status !== 'success' && <span className="font-semibold text-rose-600">Failed</span>}
                      </div>
                      {call.safe_error && <p className="truncate rounded bg-rose-50/60 px-2 py-1 font-mono text-[10px] text-rose-600">{call.safe_error}</p>}
                    </li>
                  );
                })}
              </ul>
            )}
          </section>

          <div className="flex items-center justify-between border-t border-slate-200 pt-3">
            <span className="text-xs text-slate-500">Need to change keys or models?</span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                onOpenChange(false);
                navigate(`/admin/businesses/${business.id}?tab=ai_knowledge&ai=configuration`);
              }}
              className="border-slate-200 text-xs text-slate-700 hover:bg-slate-50"
            >
              Open AI Configuration
              <ArrowUpRight className="ml-1 h-3.5 w-3.5 text-slate-400" />
            </Button>
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
