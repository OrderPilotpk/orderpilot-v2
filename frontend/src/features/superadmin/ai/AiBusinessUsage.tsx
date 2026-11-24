import React, { useState, useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { Building2, Search, ArrowUpRight, AlertCircle, RefreshCw } from 'lucide-react';
import { adminAiApi } from './api/adminAiApi';
import { AiSectionHeading, AiStatusBadge } from './AiUsageUi';
import { labelize } from './api/adminAiViewModels';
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
      <section className="rounded-2xl border border-line bg-paper p-5">
        <AiSectionHeading
          icon={Building2}
          title="Businesses AI Operations"
          description="Operational AI runtime configurations, health, and internal telemetry across active businesses."
        />

        {/* Filters Toolbar */}
        <div className="mt-4 space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <div className="relative min-w-56 flex-1">
              <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-ink-subtle" />
              <input
                type="text"
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                placeholder="Search business name or phone…"
                className="h-9 w-full rounded-xl border border-line bg-paper pl-8 pr-3 text-xs text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
              />
            </div>

            <select
              aria-label="Filter by provider mode"
              value={providerMode}
              onChange={(e) => {
                setProviderMode(e.target.value);
                setPage(1);
              }}
              className="h-9 rounded-xl border border-line bg-paper px-3 text-xs text-ink focus:border-accent focus:outline-none"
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
              className="h-9 rounded-xl border border-line bg-paper px-3 text-xs text-ink focus:border-accent focus:outline-none"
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
              className="h-9 rounded-xl border border-line bg-paper px-3 text-xs text-ink focus:border-accent focus:outline-none"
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
              className="h-9 rounded-xl border border-line bg-paper px-3 text-xs text-ink focus:border-accent focus:outline-none"
            >
              <option value="">All effective models</option>
              {modelsQuery.data?.map((m) => (
                <option key={m.id} value={m.provider_model_id}>
                  {m.display_name} ({m.provider_model_id})
                </option>
              ))}
            </select>
          </div>

          <div className="flex flex-wrap items-center gap-2 pt-1 border-t border-line">
            <div className="flex flex-wrap items-center gap-2 text-sm text-ink-muted">
              <span className="font-medium text-ink-muted">Activity range</span>
              <span>From</span>
              <input
                type="date"
                aria-label="Activity from"
                value={dateFrom}
                onChange={(e) => {
                  setDateFrom(e.target.value);
                  setPage(1);
                }}
                className="min-h-11 rounded-lg border border-line bg-paper px-2 text-base text-ink focus:border-accent focus:outline-none sm:h-8 sm:min-h-0 sm:text-xs"
              />
              <span>To</span>
              <input
                type="date"
                aria-label="Activity to"
                value={dateTo}
                onChange={(e) => {
                  setDateTo(e.target.value);
                  setPage(1);
                }}
                className="min-h-11 rounded-lg border border-line bg-paper px-2 text-base text-ink focus:border-accent focus:outline-none sm:h-8 sm:min-h-0 sm:text-xs"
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
                className="h-8 text-xs text-ink-muted hover:text-ink"
              >
                Reset filters
              </Button>
            )}
          </div>
        </div>
      </section>

      {/* Table Section */}
      <section className="overflow-hidden rounded-2xl border border-line bg-paper">
        {query.isLoading ? (
          <div className="p-5 space-y-3">
            {[1, 2, 3, 4, 5].map((i) => (
              <Skeleton key={i} className="h-12 w-full rounded-xl" />
            ))}
          </div>
        ) : query.isError || !query.data ? (
          <div className="p-8 text-center text-xs text-danger">
            <AlertCircle className="mx-auto mb-2 h-5 w-5 text-danger" />
            <p>Unable to load businesses telemetry data.</p>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => query.refetch()}
              className="mt-3 rounded-xl border-danger/30 text-xs text-danger"
            >
              <RefreshCw className="mr-1 h-3 w-3" /> Retry
            </Button>
          </div>
        ) : query.data.data.length === 0 ? (
          <div className="p-8 text-center text-xs text-ink-muted">
            No businesses match these filters.
          </div>
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="w-full min-w-[1100px] text-left text-xs">
                <thead className="border-b border-line bg-counter text-xs font-bold text-ink-muted">
                  <tr>
                    <th className="px-4 py-3">Business</th>
                    <th className="px-4 py-3">AI Bot</th>
                    <th className="px-4 py-3">Provider Mode</th>
                    <th className="px-4 py-3">Effective Model</th>
                    <th className="px-4 py-3 text-right">Calls</th>
                    <th className="px-4 py-3 text-right">Success</th>
                    <th className="px-4 py-3 text-right">Tokens</th>

                    <th className="px-4 py-3">Last Activity</th>
                    <th className="px-4 py-3">Health</th>
                    <th className="px-4 py-3 text-center">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-line">
                  {query.data.data.map((row) => (
                    <tr key={row.id} className="hover:bg-counter transition-colors">
                      <td className="px-4 py-3 font-semibold text-ink">
                        {row.name}
                        <div className="text-xs font-normal text-ink-subtle capitalize">{row.type}</div>
                      </td>
                      <td className="px-4 py-3">
                        <AiStatusBadge status={row.ai_enabled ? 'Enabled' : 'Disabled'} />
                      </td>
                      <td className="px-4 py-3 text-ink">
                        <span className="font-medium">
                          {row.provider_mode === 'business_api' ? 'BYOK (Customer)' : 'Managed'}
                        </span>
                        {row.credential_configured && row.provider_mode === 'business_api' && (
                          <span className="ml-1.5 text-xs text-accent-strong font-semibold">● Key Active</span>
                        )}
                      </td>
                      <td className="px-4 py-3 text-ink">
                        <div className="font-mono text-xs text-ink">
                          {row.effective_model ?? 'Default'}
                        </div>
                        <Badge
                          variant="secondary"
                          className="mt-0.5 text-xs font-semibold text-ink-muted px-1.5 py-0"
                        >
                          {row.model_inheritance === 'override' ? 'Business Override' : 'Global Default'}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 text-right font-medium text-ink">{row.calls.toLocaleString()}</td>
                      <td className="px-4 py-3 text-right text-ink">
                        {row.success_rate === null ? '—' : `${row.success_rate}%`}
                      </td>
                      <td className="px-4 py-3 text-right text-ink">{row.tokens.toLocaleString()}</td>

                      <td className="px-4 py-3 text-xs text-ink-muted">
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
                          className="rounded-xl border-line text-xs h-7 px-2.5 font-semibold text-ink hover:bg-accent-soft hover:text-accent hover:border-accent/30"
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
              <div className="flex items-center justify-between border-t border-line p-4 text-xs text-ink-muted">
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
                    className="rounded-xl border-line text-xs h-8 px-3"
                  >
                    Previous
                  </Button>
                  <span className="text-ink font-semibold text-xs">
                    {query.data.meta.current_page} / {query.data.meta.last_page || 1}
                  </span>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={page >= query.data.meta.last_page}
                    onClick={() => setPage(page + 1)}
                    className="rounded-xl border-line text-xs h-8 px-3"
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
