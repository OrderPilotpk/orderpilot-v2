import React, { useState, useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { Building2, Search, ArrowUpRight, AlertCircle, RefreshCw } from 'lucide-react';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading, AiStatusBadge } from './AiUsageUi';
import { displayMoney, labelize } from './api/adminAiViewModels';
import { Button } from '../../../components/ui/button';
import { Skeleton } from '../../../components/ui/skeleton';
import { Badge } from '../../../components/ui/badge';

export function AiBusinessUsage() {
  const navigate = useNavigate();
  const [search, setSearch] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [providerMode, setProviderMode] = useState('');
  const [health, setHealth] = useState('');
  const [aiEnabled, setAiEnabled] = useState('');
  const [model, setModel] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);

  // Debounce search
  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch(search);
      setPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [search]);

  const modelsQuery = useQuery({
    queryKey: ['admin-ai-models'],
    queryFn: adminAiApi.getModels,
  });

  const query = useQuery({
    queryKey: ['admin-ai-businesses', debouncedSearch, providerMode, health, aiEnabled, model, dateFrom, dateTo, page],
    queryFn: () =>
      adminAiApi.getBusinesses({
        search: debouncedSearch || undefined,
        provider_mode: providerMode || undefined,
        health: health || undefined,
        ai_enabled: aiEnabled || undefined,
        model: model || undefined,
        date_from: dateFrom ? `${dateFrom}T00:00:00Z` : undefined,
        date_to: dateTo ? `${dateTo}T23:59:59Z` : undefined,
        page,
        per_page: 20,
      }),
  });

  return (
    <div className="space-y-5">
      <section className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs">
        <AiSectionHeading
          icon={Building2}
          title="Businesses AI Operations"
          description="Operational AI runtime configurations, health, and internal Gemini cost allocation across active businesses."
        />

        {/* Filters Toolbar */}
        <div className="mt-4 space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-56 flex-1">
              <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search business name or phone…"
                className="h-9 w-full rounded-xl border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <select
              aria-label="Filter by provider mode"
              value={providerMode}
              onChange={(e) => {
                setProviderMode(e.target.value);
                setPage(1);
              }}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All provider modes</option>
              <option value="managed">Managed by OrderPilot</option>
              <option value="business_api">BYOK (Customer key)</option>
            </select>

            <select
              aria-label="Filter by runtime health"
              value={health}
              onChange={(e) => {
                setHealth(e.target.value);
                setPage(1);
              }}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All health states</option>
              <option value="healthy">Healthy</option>
              <option value="errors">Errors / Warnings</option>
              <option value="no_data">No activity</option>
            </select>

            <select
              aria-label="Filter by AI enablement"
              value={aiEnabled}
              onChange={(e) => {
                setAiEnabled(e.target.value);
                setPage(1);
              }}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All AI states</option>
              <option value="true">AI Enabled</option>
              <option value="false">AI Disabled</option>
            </select>

            <select
              aria-label="Filter by effective model"
              value={model}
              onChange={(e) => {
                setModel(e.target.value);
                setPage(1);
              }}
              className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="">All effective models</option>
              {modelsQuery.data?.map((m) => (
                <option key={m.id} value={m.provider_model_id}>
                  {m.display_name} ({m.provider_model_id})
                </option>
              ))}
            </select>
          </div>

          <div className="flex flex-wrap items-center gap-2 pt-1 border-t border-slate-100">
            <div className="flex items-center gap-1.5 text-xs text-slate-600">
              <span className="font-medium text-slate-500">Activity Range:</span>
              <span>From:</span>
              <input
                type="date"
                value={dateFrom}
                onChange={(e) => {
                  setDateFrom(e.target.value);
                  setPage(1);
                }}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
              />
              <span>To:</span>
              <input
                type="date"
                value={dateTo}
                onChange={(e) => {
                  setDateTo(e.target.value);
                  setPage(1);
                }}
                className="h-8 rounded-lg border border-slate-200 bg-white px-2 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
              />
            </div>
            {(dateFrom || dateTo || model || providerMode || health || aiEnabled || search) && (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                onClick={() => {
                  setSearch('');
                  setProviderMode('');
                  setHealth('');
                  setAiEnabled('');
                  setModel('');
                  setDateFrom('');
                  setDateTo('');
                  setPage(1);
                }}
                className="h-8 text-xs text-slate-500 hover:text-slate-900"
              >
                Reset filters
              </Button>
            )}
          </div>
        </div>
      </section>

      {/* Table Section */}
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
        {query.isLoading ? (
          <div className="p-5 space-y-3">
            {[1, 2, 3, 4, 5].map((i) => (
              <Skeleton key={i} className="h-12 w-full rounded-xl" />
            ))}
          </div>
        ) : query.isError || !query.data ? (
          <div className="p-8 text-center text-xs text-rose-700">
            <AlertCircle className="mx-auto mb-2 h-5 w-5 text-rose-600" />
            <p>Unable to load businesses telemetry data.</p>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => query.refetch()}
              className="mt-3 rounded-xl border-rose-300 text-xs text-rose-700"
            >
              <RefreshCw className="mr-1 h-3 w-3" /> Retry
            </Button>
          </div>
        ) : query.data.data.length === 0 ? (
          <div className="p-8 text-center text-xs text-slate-500">
            No businesses match these filters.
          </div>
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="w-full min-w-[1100px] text-left text-xs">
                <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
                  <tr>
                    <th className="px-4 py-3">Business</th>
                    <th className="px-4 py-3">AI Bot</th>
                    <th className="px-4 py-3">Provider Mode</th>
                    <th className="px-4 py-3">Effective Model</th>
                    <th className="px-4 py-3 text-right">Calls</th>
                    <th className="px-4 py-3 text-right">Success</th>
                    <th className="px-4 py-3 text-right">Tokens</th>
                    <th className="px-4 py-3 text-right">Provider Cost</th>
                    <th className="px-4 py-3">Last Activity</th>
                    <th className="px-4 py-3">Health</th>
                    <th className="px-4 py-3 text-center">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {query.data.data.map((row) => (
                    <tr key={row.id} className="hover:bg-slate-50/80 transition-colors">
                      <td className="px-4 py-3 font-semibold text-slate-900">
                        {row.name}
                        <div className="text-[11px] font-normal text-slate-400 capitalize">{row.type}</div>
                      </td>
                      <td className="px-4 py-3">
                        <AiStatusBadge status={row.ai_enabled ? 'Enabled' : 'Disabled'} />
                      </td>
                      <td className="px-4 py-3 text-slate-700">
                        <span className="font-medium">
                          {row.provider_mode === 'business_api' ? 'BYOK (Customer)' : 'Managed'}
                        </span>
                        {row.credential_configured && row.provider_mode === 'business_api' && (
                          <span className="ml-1.5 text-[10px] text-emerald-600 font-semibold">● Key Active</span>
                        )}
                      </td>
                      <td className="px-4 py-3 text-slate-700">
                        <div className="font-mono text-[11px] text-slate-900">
                          {row.effective_model ?? 'Default'}
                        </div>
                        <Badge
                          variant="secondary"
                          className="mt-0.5 text-[9px] font-semibold text-slate-500 px-1.5 py-0"
                        >
                          {row.model_inheritance === 'override' ? 'Business Override' : 'Global Default'}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 text-right font-medium text-slate-900">{row.calls.toLocaleString()}</td>
                      <td className="px-4 py-3 text-right text-slate-700">
                        {row.success_rate === null ? '—' : `${row.success_rate}%`}
                      </td>
                      <td className="px-4 py-3 text-right text-slate-700">{row.tokens.toLocaleString()}</td>
                      <td className="px-4 py-3 text-right font-semibold text-slate-900">
                        {displayMoney(row.provider_cost)}
                      </td>
                      <td className="px-4 py-3 text-[11px] text-slate-500">
                        {row.last_activity ? new Date(row.last_activity).toLocaleString() : 'No activity'}
                      </td>
                      <td className="px-4 py-3">
                        <AiStatusBadge status={labelize(row.health)} />
                      </td>
                      <td className="px-4 py-3 text-center">
                        <Button
                          type="button"
                          variant="outline"
                          size="sm"
                          onClick={() =>
                            navigate(`/admin/businesses/${row.id}?tab=ai_knowledge&ai=configuration`)
                          }
                          className="rounded-xl border-slate-200 text-[11px] h-7 px-2.5 font-semibold text-slate-700 hover:bg-emerald-50 hover:text-[#16A34A] hover:border-emerald-300"
                        >
                          Configure <ArrowUpRight className="ml-1 h-3 w-3" />
                        </Button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {/* Pagination */}
            {query.data.meta && (
              <div className="flex items-center justify-between border-t border-slate-100 p-4 text-xs text-slate-500">
                <span>
                  Showing {Math.min((query.data.meta.current_page - 1) * query.data.meta.per_page + 1, query.data.meta.total)}–
                  {Math.min(query.data.meta.current_page * query.data.meta.per_page, query.data.meta.total)} of{' '}
                  {query.data.meta.total} businesses
                </span>
                <div className="flex items-center gap-2">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={page <= 1}
                    onClick={() => setPage(page - 1)}
                    className="rounded-xl border-slate-200 text-xs h-8 px-3"
                  >
                    Previous
                  </Button>
                  <span className="text-slate-700 font-semibold text-xs">
                    {query.data.meta.current_page} / {query.data.meta.last_page || 1}
                  </span>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={page >= query.data.meta.last_page}
                    onClick={() => setPage(page + 1)}
                    className="rounded-xl border-slate-200 text-xs h-8 px-3"
                  >
                    Next
                  </Button>
                </div>
              </div>
            )}
          </>
        )}
      </section>
    </div>
  );
}
