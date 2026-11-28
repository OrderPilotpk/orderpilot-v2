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
      <SheetContent side="right" className="w-full overflow-y-auto border-l border-line bg-paper p-0 sm:max-w-md">
        <div className="border-b border-line p-5">
          <SheetHeader className="space-y-1 text-left">
            <div className="flex items-center justify-between gap-2 pr-6">
              <SheetTitle className="flex items-center gap-2 text-base font-bold text-ink">
                <Building2 className="h-4 w-4 text-ink-muted" />
                {business.name}
              </SheetTitle>
              <Badge
                variant="outline"
                className={business.provider_mode === 'business_api' ? 'border-purple-200 bg-purple-50 text-purple-700' : 'border-accent/30 bg-accent-soft text-accent-strong'}
              >
                Current Config: {business.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
              </Badge>
            </div>
            <SheetDescription className="text-xs text-ink-muted">
              AI provider cost for {periodLabel}. Each call is costed under the mode it ran in, not today&apos;s setting.
            </SheetDescription>
          </SheetHeader>
        </div>

        <div className="space-y-4 p-5">
          <dl className="grid grid-cols-3 gap-2 text-xs" data-testid="cost-detail-figures">
            <div className="rounded-lg border border-accent/30 bg-accent-soft/40 p-2.5">
              <dt className="text-xs font-semibold uppercase tracking-wider text-accent-strong">OrderPilot expense</dt>
              <dd className="mt-1 text-sm font-bold text-emerald-950">{managedRender.headline}</dd>
              {managedRender.secondary && <dd className={`mt-0.5 text-xs ${managedRender.isPending ? 'font-medium text-warning' : 'text-accent-strong'}`}>{managedRender.secondary}</dd>}
            </div>
            <div className="rounded-lg border border-purple-200 bg-purple-50/40 p-2.5">
              <dt className="text-xs font-semibold uppercase tracking-wider text-purple-700">Customer-key usage</dt>
              <dd className="mt-1 text-sm font-bold text-purple-950">{byokRender.headline}</dd>
              <dd className={`mt-0.5 text-xs ${byokRender.isPending ? 'font-medium text-warning' : 'text-purple-700'}`}>{byokRender.secondary ?? "Not OrderPilot's cost"}</dd>
            </div>
            <div className="rounded-lg border border-line p-2.5">
              <dt className="text-xs font-semibold uppercase tracking-wider text-ink-muted">Activity</dt>
              <dd className="mt-1 text-sm font-bold text-ink">{business.calls.toLocaleString()} calls</dd>
              <dd className="mt-0.5 text-xs text-ink-muted">{business.tokens.toLocaleString()} tokens</dd>
            </div>
          </dl>

          {unconvertedPkrCalls > 0 && (
            <p className="flex items-start gap-2 rounded-lg border border-warning/30 bg-warning-soft/80 p-2.5 text-xs text-warning">
              <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-warning" />
              <span><strong>{unconvertedPkrCalls} call(s)</strong> have calculated USD cost but pending PKR conversion. Authoritative USD is shown.</span>
            </p>
          )}
          {unresolvedCalls > 0 && (
            <p className="flex items-start gap-2 rounded-lg border border-danger/30 bg-danger-soft/70 p-2.5 text-xs text-danger">
              <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-danger" />
              <span><strong>{unresolvedCalls} calls</strong> with uncalculated or incomplete cost metering. They are not priced at Rs 0.</span>
            </p>
          )}

          <section aria-label="Recent provider calls" className="space-y-2">
            <div className="flex items-center justify-between">
              <h4 className="text-xs font-bold uppercase tracking-wider text-ink">Recent provider calls</h4>
              <Button variant="ghost" size="sm" onClick={() => diagnosticsQuery.refetch()} className="min-h-11 sm:min-h-0 sm:h-7 text-xs text-ink-muted hover:text-ink">
                <RefreshCw className={`mr-1 h-3 w-3 ${diagnosticsQuery.isFetching ? 'animate-spin' : ''}`} />
                Refresh
              </Button>
            </div>

            {diagnosticsQuery.isLoading ? (
              <div className="space-y-1.5">{[1, 2, 3].map((i) => <Skeleton key={i} className="h-10 w-full rounded-lg" />)}</div>
            ) : diagnosticsQuery.isError ? (
              <p className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-center text-xs text-danger">Unable to load recent provider calls for this restaurant.</p>
            ) : calls.length === 0 ? (
              <p className="rounded-lg border border-dashed border-line p-3 text-center text-xs text-ink-muted" data-testid="cost-detail-no-calls">No calls in this period.</p>
            ) : (
              <ul className="divide-y divide-line rounded-lg border border-line">
                {calls.map((call) => {
                  const isManaged = call.provider_mode === 'managed';
                  const costPkr = call.provider_cost_pkr;
                  return (
                    <li key={call.id} className="space-y-0.5 px-3 py-2 text-xs">
                      <div className="flex items-center justify-between gap-2">
                        <span className="flex items-center gap-1.5">
                          <Badge variant="outline" className={isManaged ? 'border-accent/30 bg-accent-soft px-1 py-0 text-xs font-semibold text-accent-strong' : 'border-purple-200 bg-purple-50 px-1 py-0 text-xs font-semibold text-purple-700'}>
                            {isManaged ? 'Managed' : 'BYOK'}
                          </Badge>
                          <span className="font-mono text-xs text-ink">{call.actual_model || call.requested_model}</span>
                        </span>
                        <span className="text-right font-semibold text-ink">
                          {call.cost_status === 'calculated' && costPkr ? (
                            displayMoney(costPkr)
                          ) : call.cost_status === 'calculated' && call.provider_cost_usd ? (
                            <>{displayMoney(call.provider_cost_usd)} <span className="text-xs font-medium text-warning">PKR pending</span></>
                          ) : (
                            <Badge variant="outline" className="border-warning/30 bg-warning-soft text-xs font-medium text-warning">{call.cost_status || 'Unresolved'}</Badge>
                          )}
                        </span>
                      </div>
                      <div className="flex items-center gap-3 text-xs text-ink-muted">
                        <span>{new Date(call.timestamp).toLocaleString()}</span>
                        <span>{call.token_summary ? (call.token_summary.input + call.token_summary.output).toLocaleString() : '—'} tokens</span>
                        {call.latency_ms !== null && <span>{call.latency_ms} ms</span>}
                        {call.status !== 'success' && <span className="font-semibold text-danger">Failed</span>}
                      </div>
                      {call.safe_error && <p className="truncate rounded bg-danger-soft/60 px-2 py-1 font-mono text-xs text-danger">{call.safe_error}</p>}
                    </li>
                  );
                })}
              </ul>
            )}
          </section>

          <div className="flex items-center justify-between border-t border-line pt-3">
            <span className="text-xs text-ink-muted">Need to change keys or models?</span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                onOpenChange(false);
                navigate(`/admin/businesses/${business.id}?tab=ai_knowledge&ai=configuration`);
              }}
              className="border-line text-xs text-ink hover:bg-counter"
            >
              Open AI Configuration
              <ArrowUpRight className="ml-1 h-3.5 w-3.5 text-ink-subtle" />
            </Button>
          </div>
        </div>
      </SheetContent>
    </Sheet>
  );
}
