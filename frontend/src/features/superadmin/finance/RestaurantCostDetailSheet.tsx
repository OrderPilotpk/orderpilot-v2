import React from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import {
  AlertTriangle,
  ArrowUpRight,
  Building2,
  Clock,
  Cpu,
  DollarSign,
  FileQuestion,
  Layers,
  RefreshCw,
  Server,
  ShieldCheck,
  Zap,
} from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '../../../components/ui/sheet';
import { Skeleton } from '../../../components/ui/skeleton';
import { adminAiApi, AdminBusinessRow } from '../ai/api/adminAiApi';
import { displayMoney } from '../ai/api/adminAiViewModels';

interface RestaurantCostDetailSheetProps {
  business: AdminBusinessRow | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  periodLabel: string;
  dateFrom?: string;
  dateTo?: string;
}

export function RestaurantCostDetailSheet({
  business,
  open,
  onOpenChange,
  periodLabel,
  dateFrom,
  dateTo,
}: RestaurantCostDetailSheetProps) {
  const navigate = useNavigate();

  const diagnosticsQuery = useQuery({
    queryKey: ['admin-restaurant-cost-diagnostics', business?.id, dateFrom, dateTo],
    queryFn: () =>
      adminAiApi.getDiagnostics({
        business_id: business?.id,
        date_from: dateFrom,
        date_to: dateTo,
        per_page: 10,
      }),
    enabled: open && !!business?.id,
  });

  if (!business) return null;

  const managedCost = business.provider_costs?.managed ?? null;
  const byokCost = business.provider_costs?.byok ?? null;
  const totalCost = business.provider_costs?.total ?? business.provider_cost ?? null;
  const unresolvedCalls = business.unresolved_cost_calls ?? 0;
  const unconvertedPkrCalls = business.pkr_unconverted_call_count ?? 0;

  const renderSegmentCost = (segment?: any) => {
    if (!segment) return { headline: '—', secondary: null, isPending: false };
    if ('amount' in segment) {
      return { headline: displayMoney(segment), secondary: null, isPending: false };
    }
    const hasUnconverted = (segment.pkr_unconverted_call_count ?? 0) > 0;
    if (!segment.pkr && hasUnconverted) {
      return {
        headline: displayMoney(segment.usd),
        secondary: `PKR conversion pending for ${segment.pkr_unconverted_call_count} call(s)`,
        isPending: true,
      };
    }
    return {
      headline: displayMoney(segment.pkr),
      secondary: segment.usd ? `Authoritative USD: ${displayMoney(segment.usd)}` : null,
      isPending: false,
    };
  };

  const managedRender = renderSegmentCost(managedCost);
  const byokRender = renderSegmentCost(byokCost);
  const totalRender = renderSegmentCost(totalCost);

  const calls = diagnosticsQuery.data?.data ?? [];

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="w-full sm:max-w-xl overflow-y-auto p-0 border-l border-slate-200 bg-slate-50/50">
        <div className="p-6 bg-white border-b border-slate-200">
          <SheetHeader className="text-left space-y-1">
            <div className="flex items-center justify-between gap-2">
              <SheetTitle className="text-lg font-bold text-slate-900 flex items-center gap-2">
                <Building2 className="h-5 w-5 text-slate-500" />
                {business.name}
              </SheetTitle>
              <Badge
                variant="outline"
                className={
                  business.provider_mode === 'business_api'
                    ? 'border-purple-200 bg-purple-50 text-purple-700'
                    : 'border-emerald-200 bg-emerald-50 text-emerald-700'
                }
              >
                Current Config: {business.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
              </Badge>
            </div>
            <SheetDescription className="text-xs text-slate-500">
              Internal provider cost breakdown and recent calls for {periodLabel}.
            </SheetDescription>
          </SheetHeader>

          <div className="mt-3 rounded-lg border border-amber-200 bg-amber-50/70 p-2.5 text-[11px] text-amber-800 flex items-start gap-2">
            <ShieldCheck className="h-4 w-4 text-amber-600 mt-0.5 shrink-0" />
            <span>
              <strong>Historical Mode Truth:</strong> Cost attribution reflects the exact provider mode active when each call ran.
              Switching current configuration does not alter past cost allocation.
            </span>
          </div>
        </div>

        <div className="p-6 space-y-6">
          {/* Summary Cards */}
          <div className="grid grid-cols-2 gap-3">
            <div className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-3.5">
              <span className="text-[11px] font-semibold text-emerald-700 uppercase tracking-wider block">
                Managed AI Provider Cost
              </span>
              <span className="text-lg font-bold text-emerald-950 mt-1 block">
                {managedRender.headline}
              </span>
              {managedRender.isPending ? (
                <span className="text-[10px] text-amber-700 font-medium block mt-0.5">
                  {managedRender.secondary}
                </span>
              ) : (
                <span className="text-[10px] text-emerald-700 block mt-0.5">
                  {managedRender.secondary || 'Calculated for managed mode (not invoice reconciled)'}
                </span>
              )}
            </div>

            <div className="rounded-xl border border-purple-200 bg-purple-50/40 p-3.5">
              <span className="text-[11px] font-semibold text-purple-700 uppercase tracking-wider block">
                BYOK Metered Cost
              </span>
              <span className="text-lg font-bold text-purple-950 mt-1 block">
                {byokRender.headline}
              </span>
              {byokRender.isPending ? (
                <span className="text-[10px] text-amber-700 font-medium block mt-0.5">
                  {byokRender.secondary}
                </span>
              ) : (
                <span className="text-[10px] text-purple-700 block mt-0.5">
                  {byokRender.secondary || 'Calculated provider value for customer API keys'}
                </span>
              )}
            </div>

            <div className="rounded-xl border border-slate-200 bg-white p-3.5">
              <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider block">
                Total Metered Cost
              </span>
              <span className="text-base font-bold text-slate-900 mt-1 block">
                {totalRender.headline}
              </span>
              {totalRender.isPending ? (
                <span className="text-[10px] text-amber-700 font-medium block mt-0.5">
                  {totalRender.secondary}
                </span>
              ) : (
                <span className="text-[10px] text-slate-500 block mt-0.5">
                  {totalRender.secondary || 'Combined provider metered value'}
                </span>
              )}
            </div>

            <div className="rounded-xl border border-slate-200 bg-white p-3.5">
              <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider block">
                Activity Volume
              </span>
              <span className="text-base font-bold text-slate-900 mt-1 block">
                {business.calls.toLocaleString()} calls
              </span>
              <span className="text-[10px] text-slate-500 block mt-0.5">
                {business.tokens.toLocaleString()} tokens
              </span>
            </div>
          </div>

          {unconvertedPkrCalls > 0 && (
            <div className="rounded-xl border border-amber-200 bg-amber-50/80 p-3 flex items-center justify-between text-xs text-amber-900">
              <div className="flex items-center gap-2">
                <AlertTriangle className="h-4 w-4 text-amber-600 shrink-0" />
                <span>
                  <strong>{unconvertedPkrCalls} call(s)</strong> have calculated USD cost but pending PKR conversion. Authoritative USD is shown.
                </span>
              </div>
              <span className="text-[11px] font-semibold text-amber-700">PKR Pending</span>
            </div>
          )}

          {unresolvedCalls > 0 && (
            <div className="rounded-xl border border-rose-200 bg-rose-50/70 p-3 flex items-center justify-between text-xs text-rose-800">
              <div className="flex items-center gap-2">
                <AlertTriangle className="h-4 w-4 text-rose-600 shrink-0" />
                <span>
                  <strong>{unresolvedCalls} calls</strong> with uncalculated or incomplete cost metering.
                </span>
              </div>
              <span className="text-[11px] font-semibold text-rose-700">Not priced at Rs 0</span>
            </div>
          )}

          {/* Recent Provider Calls Section */}
          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <div className="flex items-center gap-2">
                <Clock className="h-4 w-4 text-slate-500" />
                <h4 className="text-xs font-bold uppercase tracking-wider text-slate-700">
                  Provider Calls ({periodLabel})
                </h4>
              </div>
              <Button
                variant="ghost"
                size="sm"
                onClick={() => diagnosticsQuery.refetch()}
                className="h-7 text-[11px] text-slate-500 hover:text-slate-900"
              >
                <RefreshCw className={`h-3 w-3 mr-1 ${diagnosticsQuery.isFetching ? 'animate-spin' : ''}`} />
                Refresh
              </Button>
            </div>

            {diagnosticsQuery.isLoading ? (
              <div className="space-y-2">
                {[1, 2, 3, 4].map((i) => (
                  <Skeleton key={i} className="h-16 w-full rounded-xl" />
                ))}
              </div>
            ) : diagnosticsQuery.isError ? (
              <div className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-center text-xs text-rose-700">
                <AlertTriangle className="mx-auto h-5 w-5 text-rose-600 mb-1" />
                Unable to load recent provider calls for this restaurant.
              </div>
            ) : calls.length === 0 ? (
              <div className="rounded-xl border border-dashed border-slate-200 bg-white p-6 text-center text-xs text-slate-500">
                <FileQuestion className="mx-auto h-6 w-6 text-slate-400 mb-1.5" />
                No provider calls recorded for this restaurant in the selected period.
              </div>
            ) : (
              <div className="space-y-2">
                {calls.map((call) => {
                  const isManaged = call.provider_mode === 'managed';
                  const isSuccess = call.status === 'success';
                  const costPkr = call.provider_cost_pkr;

                  return (
                    <div
                      key={call.id}
                      className="rounded-xl border border-slate-200/90 bg-white p-3 shadow-xs hover:border-slate-300 transition-colors space-y-1.5"
                    >
                      <div className="flex items-center justify-between text-xs">
                        <div className="flex items-center gap-2">
                          <Badge
                            variant="outline"
                            className={
                              isManaged
                                ? 'border-emerald-200 bg-emerald-50 text-[10px] text-emerald-700 font-semibold'
                                : 'border-purple-200 bg-purple-50 text-[10px] text-purple-700 font-semibold'
                            }
                          >
                            {isManaged ? 'Managed' : 'BYOK'}
                          </Badge>
                          <span className="font-mono text-[11px] text-slate-700">
                            {call.actual_model || call.requested_model}
                          </span>
                        </div>
                        <span className="text-[11px] text-slate-400">
                          {new Date(call.timestamp).toLocaleString()}
                        </span>
                      </div>

                      <div className="flex items-center justify-between text-xs pt-1 border-t border-slate-100">
                        <div className="flex items-center gap-3 text-[11px] text-slate-500">
                          <span>
                            Tokens: {call.token_summary ? (call.token_summary.input + call.token_summary.output).toLocaleString() : '—'}
                          </span>
                          {call.latency_ms !== null && <span>{call.latency_ms} ms</span>}
                          {!isSuccess && (
                            <span className="text-rose-600 font-semibold">Failed</span>
                          )}
                        </div>

                        <div className="text-right">
                          {call.cost_status === 'calculated' && costPkr ? (
                            <span className="font-semibold text-slate-900 text-xs">
                              {displayMoney(costPkr)}
                            </span>
                          ) : call.cost_status === 'calculated' && call.provider_cost_usd ? (
                            <div className="text-right">
                              <span className="font-semibold text-slate-900 text-xs block">
                                {displayMoney(call.provider_cost_usd)}
                              </span>
                              <span className="text-[10px] text-amber-700 font-medium">PKR pending</span>
                            </div>
                          ) : (
                            <Badge variant="outline" className="border-amber-200 bg-amber-50 text-[10px] text-amber-700 font-medium">
                              {call.cost_status || 'Unresolved'}
                            </Badge>
                          )}
                        </div>
                      </div>

                      {call.safe_error && (
                        <p className="text-[10px] text-rose-600 bg-rose-50/60 rounded px-2 py-1 font-mono truncate">
                          {call.safe_error}
                        </p>
                      )}
                    </div>
                  );
                })}
              </div>
            )}
          </div>

          {/* Secondary Link to AI Configuration */}
          <div className="pt-2 border-t border-slate-200 flex items-center justify-between">
            <span className="text-xs text-slate-500">Need to modify keys or models?</span>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => {
                onOpenChange(false);
                navigate(`/admin/businesses/${business.id}?tab=ai_knowledge&ai=configuration`);
              }}
              className="text-xs text-slate-700 border-slate-200 hover:bg-slate-50"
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
