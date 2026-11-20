import { Fragment, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ChevronDown, ChevronUp, FileText, History } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../../../components/ui/card';
import { Skeleton } from '../../../components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../components/ui/table';
import { commercialBillingAdminApi, type CommercialPolicyAuditRow } from '../api/commercialBillingAdminApi';

function translateAuditAction(action: string): string {
  switch (action) {
    case 'policy_updated':
      return 'Billing policy updated';
    case 'payg_pricing_changed':
      return 'PAYG pricing updated';
    case 'receiving_account_created':
      return 'Receiving account added';
    case 'receiving_account_updated':
      return 'Receiving account updated';
    case 'receiving_account_deactivated':
      return 'Receiving account disabled';
    case 'receiving_account_reactivated':
      return 'Receiving account enabled';
    default:
      return action.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
  }
}

function formatAuditTimestamp(isoString: string): string {
  try {
    const date = new Date(isoString);
    if (isNaN(date.getTime())) return isoString;
    return date.toLocaleString('en-US', {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    });
  } catch {
    return isoString;
  }
}

/** Immutable audit trail of platform billing policy, pay-as-you-go pricing and receiving-account changes. Read-only. */
export function PolicyHistorySection() {
  const [auditPage, setAuditPage] = useState(1);
  const [expandedAuditId, setExpandedAuditId] = useState<string | null>(null);
  const auditQuery = useQuery({
    queryKey: ['commercial-setup-audit', auditPage],
    queryFn: () => commercialBillingAdminApi.setupAudit({ page: auditPage, per_page: 15 }),
  });

  return (
    <Card className="border-slate-200/80 shadow-xs" data-testid="finance-setup-audit-section">
      <CardHeader className="pb-4">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <History className="h-5 w-5 text-slate-700" />
            <CardTitle className="text-base font-semibold text-slate-900">Policy History</CardTitle>
          </div>
          <Badge variant="outline" className="text-xs font-mono">
            {auditQuery.data?.meta?.total ?? 0} {auditQuery.data?.meta?.total === 1 ? 'record' : 'records'}
          </Badge>
        </div>
        <CardDescription className="text-xs text-slate-500 mt-1">
          Immutable audit trail of changes made to platform billing settings, prepaid PAYG pricing and receiving accounts.
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4">
        {auditQuery.isLoading ? (
          <div className="space-y-2 py-4">
            <Skeleton className="h-8 w-full" />
            <Skeleton className="h-8 w-full" />
            <Skeleton className="h-8 w-full" />
          </div>
        ) : auditQuery.isError ? (
          <div className="rounded-lg border border-rose-200 bg-rose-50/40 p-4 text-center">
            <p className="text-xs text-rose-700 font-medium mb-2">Failed to load policy history.</p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => auditQuery.refetch()}
              className="text-xs border-rose-300 text-rose-700"
            >
              Retry
            </Button>
          </div>
        ) : (auditQuery.data?.data?.length ?? 0) === 0 ? (
          <div className="py-8 text-center rounded-lg border border-dashed border-slate-200">
            <FileText className="mx-auto h-8 w-8 text-slate-300 mb-2" />
            <p className="text-sm font-medium text-slate-700">No policy history recorded yet</p>
            <p className="text-xs text-slate-500 mt-0.5">Modifications to platform settings will appear here automatically.</p>
          </div>
        ) : (
          <div className="overflow-x-auto rounded-lg border border-slate-200/80">
            <Table>
              <TableHeader className="bg-slate-50/80">
                <TableRow>
                  <TableHead className="w-[180px] text-xs font-semibold text-slate-700">Action</TableHead>
                  <TableHead className="w-[180px] text-xs font-semibold text-slate-700">Changed By</TableHead>
                  <TableHead className="text-xs font-semibold text-slate-700">Reason</TableHead>
                  <TableHead className="w-[160px] text-xs font-semibold text-slate-700">When</TableHead>
                  <TableHead className="w-[80px] text-xs font-semibold text-slate-700 text-right">Details</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {auditQuery.data?.data?.map((row: CommercialPolicyAuditRow) => {
                  const isExpanded = expandedAuditId === row.id;
                  const actorDisplay = row.actor?.name || row.actor?.email || 'System / unavailable';

                  return (
                    <Fragment key={row.id}>
                      <TableRow className="hover:bg-slate-50/50">
                        <TableCell className="text-xs font-semibold text-slate-900">
                          <Badge variant="outline" className="text-[11px] font-medium bg-slate-50 text-slate-800 border-slate-200">
                            {translateAuditAction(row.action)}
                          </Badge>
                        </TableCell>
                        <TableCell className="text-xs text-slate-700">
                          <span className="font-medium text-slate-900">{actorDisplay}</span>
                          {row.actor?.email && row.actor.name && (
                            <span className="block text-[11px] text-slate-400 font-mono">{row.actor.email}</span>
                          )}
                        </TableCell>
                        <TableCell className="text-xs text-slate-600 max-w-md">
                          <span className="line-clamp-2">{row.reason || '—'}</span>
                        </TableCell>
                        <TableCell className="text-xs text-slate-500 font-mono">
                          {formatAuditTimestamp(row.created_at)}
                        </TableCell>
                        <TableCell className="text-right">
                          {(row.before || row.after) ? (
                            <Button
                              variant="ghost"
                              size="sm"
                              onClick={() => setExpandedAuditId(isExpanded ? null : row.id)}
                              className="h-7 w-7 p-0 text-slate-500 hover:text-slate-900"
                            >
                              {isExpanded ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
                            </Button>
                          ) : (
                            <span className="text-slate-300 text-xs">—</span>
                          )}
                        </TableCell>
                      </TableRow>
                      {isExpanded && (
                        <TableRow className="bg-slate-50/70 border-t-0">
                          <TableCell colSpan={5} className="p-3">
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs bg-white rounded-lg border border-slate-200 p-3">
                              <div>
                                <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider block mb-1">
                                  Previous State (Before)
                                </span>
                                {row.before ? (
                                  <pre className="p-2 rounded bg-slate-50 font-mono text-[11px] text-slate-700 overflow-x-auto">
                                    {JSON.stringify(row.before, null, 2)}
                                  </pre>
                                ) : (
                                  <span className="text-slate-400 italic">None</span>
                                )}
                              </div>
                              <div>
                                <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider block mb-1">
                                  New State (After)
                                </span>
                                {row.after ? (
                                  <pre className="p-2 rounded bg-slate-50 font-mono text-[11px] text-slate-700 overflow-x-auto">
                                    {JSON.stringify(row.after, null, 2)}
                                  </pre>
                                ) : (
                                  <span className="text-slate-400 italic">None</span>
                                )}
                              </div>
                            </div>
                          </TableCell>
                        </TableRow>
                      )}
                    </Fragment>
                  );
                })}
              </TableBody>
            </Table>
          </div>
        )}

        {/* Pagination */}
        {auditQuery.data?.meta && auditQuery.data.meta.last_page > 1 && (
          <div className="flex items-center justify-between pt-2">
            <span className="text-xs text-slate-500">
              Page {auditQuery.data.meta.current_page} of {auditQuery.data.meta.last_page} ({auditQuery.data.meta.total} total)
            </span>
            <div className="flex items-center gap-2">
              <Button
                variant="outline"
                size="sm"
                onClick={() => setAuditPage((p) => Math.max(1, p - 1))}
                disabled={auditPage <= 1 || auditQuery.isFetching}
                className="text-xs"
              >
                Previous
              </Button>
              <Button
                variant="outline"
                size="sm"
                onClick={() => setAuditPage((p) => Math.min(auditQuery.data?.meta?.last_page || 1, p + 1))}
                disabled={auditPage >= (auditQuery.data?.meta?.last_page || 1) || auditQuery.isFetching}
                className="text-xs"
              >
                Next
              </Button>
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  );
}
