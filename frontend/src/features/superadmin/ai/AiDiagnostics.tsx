import React, { useState, useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import {
  Stethoscope,
  Search,
  AlertCircle,
  RefreshCw,
  Eye,
  CheckCircle2,
  XCircle,
  Clock,
  Zap,
} from 'lucide-react';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading, AiStatusBadge } from './AiUsageUi';
import { Button } from '../../../components/ui/button';
import { Skeleton } from '../../../components/ui/skeleton';
import { Badge } from '../../../components/ui/badge';
import {
  Sheet,
  SheetContent,
  SheetHeader,
  SheetTitle,
  SheetDescription,
} from '../../../components/ui/sheet';

interface DiagnosticCall {
  id: string;
  business_id: string;
  timestamp: string;
  status: string;
  metering_state: string;
  provider_mode: string;
  requested_model: string;
  actual_model: string | null;
  attempt_index: number;
  fallback: boolean;
  http_status: number | null;
  latency_ms: number | null;
  failure_stage: string | null;
  cost_status: string | null;
  safe_error: string | null;
}

export function AiDiagnostics() {
  const [businessSearch, setBusinessSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [status, setStatus] = useState('');
  const [mode, setMode] = useState('');
  const [requestedModel, setRequestedModel] = useState('');
  const [actualModel, setActualModel] = useState('');
  const [fallbackOnly, setFallbackOnly] = useState(false);
  const [unresolvedCost, setUnresolvedCost] = useState(false);
  const [incompleteOnly, setIncompleteOnly] = useState(false);
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [selectedCall, setSelectedCall] = useState<DiagnosticCall | null>(null);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(businessSearch);
    }, 400);
    return () => clearTimeout(timer);
  }, [businessSearch]);

  const isSearchUuid = debouncedSearch.trim() === '' || /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(debouncedSearch.trim());
  const validatedBusinessId = isSearchUuid && debouncedSearch.trim() !== '' ? debouncedSearch.trim() : undefined;

  const modelsQuery = useQuery({
    queryKey: ['admin-ai-models'],
    queryFn: adminAiApi.getModels,
  });

  const diagnosticsQuery = useQuery({
    queryKey: [
      'admin-ai-diagnostics',
      validatedBusinessId,
      status,
      mode,
      requestedModel,
      actualModel,
      fallbackOnly,
      unresolvedCost,
      incompleteOnly,
      dateFrom,
      dateTo,
    ],
    queryFn: () =>
      adminAiApi.getDiagnostics({
        business_id: validatedBusinessId,
        status: status || undefined,
        provider_mode: mode || undefined,
        requested_model: requestedModel || undefined,
        actual_model: actualModel || undefined,
        fallback: fallbackOnly ? true : undefined,
        unresolved_cost: unresolvedCost ? true : undefined,
        incomplete_metering: incompleteOnly ? true : undefined,
        date_from: dateFrom ? `${dateFrom}T00:00:00Z` : undefined,
        date_to: dateTo ? `${dateTo}T23:59:59Z` : undefined,
        per_page: 50,
      }),
  });

  const calls = (diagnosticsQuery.data?.data ?? []) as DiagnosticCall[];

  return (
    <div className="space-y-6">
      <section className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs">
        <AiSectionHeading
          icon={Stethoscope}
          title="Provider Call Diagnostics"
          description="Real LLM provider attempt telemetry and failover trails. Prompts, message bodies, and secret keys are never exposed."
        />

        {/* Filters Toolbar */}
        <div className="mt-4 space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-56 flex-1">
              <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
              <input
                type="text"
                value={businessSearch}
                onChange={(e) => setBusinessSearch(e.target.value)}
                placeholder="Filter by exact Business UUID…"
                className="h-9 w-full rounded-xl border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <select
              aria-label="Filter by provider mode"
              value={mode}
              onChange={(e) => setMode(e.target.value)}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All provider modes</option>
              <option value="managed">Managed</option>
              <option value="business_api">BYOK</option>
            </select>

            <select
              aria-label="Filter by status"
              value={status}
              onChange={(e) => setStatus(e.target.value)}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All statuses</option>
              <option value="success">Success</option>
              <option value="failed">Failed</option>
              <option value="prepared">Prepared</option>
            </select>

            <select
              aria-label="Filter by requested model"
              value={requestedModel}
              onChange={(e) => setRequestedModel(e.target.value)}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All requested models</option>
              {modelsQuery.data?.map((m) => (
                <option key={m.id} value={m.provider_model_id}>
                  {m.display_name} ({m.provider_model_id})
                </option>
              ))}
            </select>

            <select
              aria-label="Filter by actual model"
              value={actualModel}
              onChange={(e) => setActualModel(e.target.value)}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All actual models</option>
              {modelsQuery.data?.map((m) => (
                <option key={m.id} value={m.provider_model_id}>
                  {m.display_name} ({m.provider_model_id})
                </option>
              ))}
            </select>
          </div>

          <div className="flex flex-wrap items-center gap-2 pt-1 border-t border-slate-100">
            <div className="flex items-center gap-1.5 text-xs text-slate-600">
              <span>From:</span>
              <input
                type="date"
                value={dateFrom}
                onChange={(e) => setDateFrom(e.target.value)}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
              />
              <span>To:</span>
              <input
                type="date"
                value={dateTo}
                onChange={(e) => setDateTo(e.target.value)}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
              />
            </div>

            <label className="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={fallbackOnly}
                onChange={(e) => setFallbackOnly(e.target.checked)}
                className="rounded text-[#16A34A] focus:ring-[#16A34A]"
              />
              Fallback only
            </label>

            <label className="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={unresolvedCost}
                onChange={(e) => setUnresolvedCost(e.target.checked)}
                className="rounded text-[#16A34A] focus:ring-[#16A34A]"
              />
              Unresolved cost
            </label>

            <label className="flex items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 cursor-pointer select-none">
              <input
                type="checkbox"
                checked={incompleteOnly}
                onChange={(e) => setIncompleteOnly(e.target.checked)}
                className="rounded text-[#16A34A] focus:ring-[#16A34A]"
              />
              Incomplete metering
            </label>

            {!isSearchUuid && (
              <span className="text-[11px] text-amber-700 font-medium">
                Enter a full 36-character UUID to filter by business
              </span>
            )}
          </div>
        </div>
      </section>

      {/* Diagnostics Table */}
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
        {diagnosticsQuery.isLoading ? (
          <div className="p-5 space-y-3">
            {[1, 2, 3, 4, 5].map((i) => (
              <Skeleton key={i} className="h-12 w-full rounded-xl" />
            ))}
          </div>
        ) : diagnosticsQuery.isError ? (
          <div className="p-8 text-center text-xs text-rose-700">
            <AlertCircle className="mx-auto mb-2 h-5 w-5 text-rose-600" />
            <p>Unable to load provider call diagnostics.</p>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => diagnosticsQuery.refetch()}
              className="mt-3 rounded-xl border-rose-300 text-xs text-rose-700"
            >
              <RefreshCw className="mr-1 h-3 w-3" /> Retry
            </Button>
          </div>
        ) : calls.length === 0 ? (
          <div className="p-8 text-center text-xs text-slate-500">
            No provider calls match these diagnostic filters.
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[1100px] text-left text-xs">
              <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
                <tr>
                  <th className="px-3.5 py-3">Timestamp</th>
                  <th className="px-3.5 py-3">Mode</th>
                  <th className="px-3.5 py-3">Requested Model</th>
                  <th className="px-3.5 py-3">Actual Model</th>
                  <th className="px-3.5 py-3 text-center">Attempt</th>
                  <th className="px-3.5 py-3">Status</th>
                  <th className="px-3.5 py-3">Failure Stage</th>
                  <th className="px-3.5 py-3 text-center">HTTP</th>
                  <th className="px-3.5 py-3 text-right">Latency</th>
                  <th className="px-3.5 py-3">Cost State</th>
                  <th className="px-3.5 py-3 text-center">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {calls.map((call) => (
                  <tr key={call.id} className="hover:bg-slate-50/80 transition-colors">
                    <td className="px-3.5 py-3 text-[11px] text-slate-600 font-mono">
                      {new Date(call.timestamp).toLocaleString()}
                    </td>
                    <td className="px-3.5 py-3">
                      <span className="font-semibold text-slate-900 capitalize">
                        {call.provider_mode === 'business_api' ? 'BYOK' : 'Managed'}
                      </span>
                    </td>
                    <td className="px-3.5 py-3 font-mono text-[11px] text-slate-700">
                      {call.requested_model}
                    </td>
                    <td className="px-3.5 py-3 font-mono text-[11px] text-slate-700">
                      {call.actual_model ?? <span className="text-slate-400">—</span>}
                    </td>
                    <td className="px-3.5 py-3 text-center">
                      <span
                        className={`inline-flex h-5 w-5 items-center justify-center rounded-full text-[10px] font-bold ${
                          call.attempt_index > 1
                            ? 'bg-amber-100 text-amber-800'
                            : 'bg-slate-100 text-slate-600'
                        }`}
                      >
                        {call.attempt_index}
                      </span>
                    </td>
                    <td className="px-3.5 py-3">
                      <AiStatusBadge status={call.status} />
                    </td>
                    <td className="px-3.5 py-3 text-slate-600">
                      {call.failure_stage ? (
                        <span className="rounded bg-rose-50 px-1.5 py-0.5 text-[11px] font-semibold text-rose-700">
                          {call.failure_stage}
                        </span>
                      ) : (
                        <span className="text-slate-400">—</span>
                      )}
                    </td>
                    <td className="px-3.5 py-3 text-center font-mono text-[11px]">
                      {call.http_status ? (
                        <span
                          className={
                            call.http_status >= 200 && call.http_status < 300
                              ? 'text-emerald-700 font-bold'
                              : 'text-rose-700 font-bold'
                          }
                        >
                          {call.http_status}
                        </span>
                      ) : (
                        <span className="text-slate-400">—</span>
                      )}
                    </td>
                    <td className="px-3.5 py-3 text-right font-medium text-slate-900">
                      {call.latency_ms !== null ? `${call.latency_ms} ms` : <span className="text-slate-400">—</span>}
                    </td>
                    <td className="px-3.5 py-3 text-slate-600">
                      <span className="capitalize">{call.cost_status?.replace(/_/g, ' ') ?? '—'}</span>
                    </td>
                    <td className="px-3.5 py-3 text-center">
                      <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setSelectedCall(call)}
                        className="rounded-xl border-slate-200 text-[11px] h-7 px-2 font-semibold text-slate-700 hover:bg-slate-100"
                      >
                        <Eye className="mr-1 h-3 w-3" /> Telemetry
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {/* Telemetry Detail Sheet */}
      {selectedCall && (
        <Sheet open={true} onOpenChange={(open) => !open && setSelectedCall(null)}>
          <SheetContent side="right" className="w-full sm:max-w-xl overflow-y-auto p-6">
            <SheetHeader className="border-b border-slate-100 pb-4">
              <div className="flex items-center justify-between">
                <div>
                  <p className="text-xs font-bold uppercase tracking-wider text-[#16A34A]">Provider Call</p>
                  <SheetTitle className="text-base font-bold text-slate-900 font-mono">
                    {selectedCall.id}
                  </SheetTitle>
                  <SheetDescription className="text-xs text-slate-500">
                    Recorded at {new Date(selectedCall.timestamp).toLocaleString()}
                  </SheetDescription>
                </div>
              </div>
            </SheetHeader>

            <div className="mt-5 space-y-4">
              <div className="grid grid-cols-2 gap-3">
                <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-3">
                  <div className="text-[10px] uppercase font-semibold text-slate-400">Status</div>
                  <div className="mt-1">
                    <AiStatusBadge status={selectedCall.status} />
                  </div>
                </div>
                <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-3">
                  <div className="text-[10px] uppercase font-semibold text-slate-400">Provider Mode</div>
                  <div className="mt-1 font-bold text-slate-900 capitalize">
                    {selectedCall.provider_mode === 'business_api' ? 'BYOK (Customer)' : 'Managed'}
                  </div>
                </div>
              </div>

              <div className="rounded-xl border border-slate-200 p-4 space-y-2 text-xs">
                <h4 className="font-bold text-slate-900 mb-2">Model &amp; Attempt Details</h4>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Business ID</span>
                  <span className="font-mono text-slate-900">{selectedCall.business_id}</span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Requested Model</span>
                  <span className="font-mono text-slate-900">{selectedCall.requested_model}</span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Actual Model</span>
                  <span className="font-mono text-slate-900">{selectedCall.actual_model ?? 'None'}</span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Attempt Index</span>
                  <span className="font-bold text-slate-900">{selectedCall.attempt_index}</span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Fallback Event</span>
                  <span className="font-semibold text-slate-900">{selectedCall.fallback ? 'Yes' : 'No'}</span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">HTTP Status Code</span>
                  <span className="font-mono font-bold text-slate-900">{selectedCall.http_status ?? 'N/A'}</span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Provider Latency</span>
                  <span className="font-bold text-slate-900">
                    {selectedCall.latency_ms !== null ? `${selectedCall.latency_ms} ms` : 'N/A'}
                  </span>
                </div>
                <div className="flex justify-between border-b border-slate-100 pb-1.5">
                  <span className="text-slate-500">Metering State</span>
                  <span className="capitalize text-slate-900">{selectedCall.metering_state}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-slate-500">Cost Calculation Status</span>
                  <span className="capitalize text-slate-900">{selectedCall.cost_status ?? 'N/A'}</span>
                </div>
              </div>

              {selectedCall.safe_error && (
                <div className="rounded-xl border border-rose-200 bg-rose-50/60 p-4 text-xs">
                  <h4 className="font-bold text-rose-800 mb-1">Sanitized Provider Error</h4>
                  <p className="text-rose-700 font-mono text-[11px] break-all leading-relaxed">
                    {selectedCall.safe_error}
                  </p>
                </div>
              )}
            </div>
          </SheetContent>
        </Sheet>
      )}
    </div>
  );
}
