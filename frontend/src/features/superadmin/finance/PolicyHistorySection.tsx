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
    <Card className="border-line shadow-subtle" data-testid="finance-setup-audit-section">
      <CardHeader className="pb-4">
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-2">
            <History className="h-5 w-5 text-ink" />
            <CardTitle className="text-base font-semibold text-ink">Policy History</CardTitle>
          </div>
          <Badge variant="outline" className="text-xs font-mono">
            {auditQuery.data?.meta?.total ?? 0} {auditQuery.data?.meta?.total === 1 ? 'record' : 'records'}
          </Badge>
        </div>
        <CardDescription className="text-xs text-ink-muted mt-1">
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
          <div className="rounded-lg border border-danger/30 bg-danger-soft/40 p-4 text-center">
            <p className="text-xs text-danger font-medium mb-2">Failed to load policy history.</p>
            <Button
              variant="outline"
              size="sm"
              onClick={() => auditQuery.refetch()}
              className="text-xs border-danger/30 text-danger"
            >
              Retry
            </Button>
          </div>
        ) : (auditQuery.data?.data?.length ?? 0) === 0 ? (
          <div className="py-8 text-center rounded-lg border border-dashed border-line">
            <FileText className="mx-auto h-8 w-8 text-ink-subtle mb-2" />
            <p className="text-sm font-medium text-ink">No policy history recorded yet</p>
            <p className="text-xs text-ink-muted mt-0.5">Modifications to platform settings will appear here automatically.</p>
          </div>
        ) : (
          <div className="overflow-x-auto rounded-lg border border-line">
            <Table>
              <TableHeader className="bg-counter">
                <TableRow>
                  <TableHead className="w-[180px] text-xs font-semibold text-ink">Action</TableHead>
                  <TableHead className="w-[180px] text-xs font-semibold text-ink">Changed By</TableHead>
                  <TableHead className="text-xs font-semibold text-ink">Reason</TableHead>
                  <TableHead className="w-[160px] text-xs font-semibold text-ink">When</TableHead>
                  <TableHead className="w-[80px] text-xs font-semibold text-ink text-right">Details</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {auditQuery.data?.data?.map((row: CommercialPolicyAuditRow) => {
                  const isExpanded = expandedAuditId === row.id;
                  const actorDisplay = row.actor?.name || row.actor?.email || 'System / unavailable';

                  return (
                    <Fragment key={row.id}>
                      <TableRow className="hover:bg-counter">
                        <TableCell className="text-xs font-semibold text-ink">
                          <Badge variant="outline" className="text-xs font-medium bg-counter text-ink border-line">
                            {translateAuditAction(row.action)}
                          </Badge>
                        </TableCell>
                        <TableCell className="text-xs text-ink">
                          <span className="font-medium text-ink">{actorDisplay}</span>
                          {row.actor?.email && row.actor.name && (
                            <span className="block text-xs text-ink-subtle font-mono">{row.actor.email}</span>
                          )}
                        </TableCell>
                        <TableCell className="text-xs text-ink-muted max-w-md">
                          <span className="line-clamp-2">{row.reason || '—'}</span>
                        </TableCell>
                        <TableCell className="text-xs text-ink-muted font-mono">
                          {formatAuditTimestamp(row.created_at)}
                        </TableCell>
                        <TableCell className="text-right">
                          {(row.before || row.after) ? (
                            <Button
                              variant="ghost"
                              size="sm"
                              onClick={() => setExpandedAuditId(isExpanded ? null : row.id)}
                              className="min-h-11 sm:min-h-0 sm:h-7 w-7 p-0 text-ink-muted hover:text-ink"
                            >
                              {isExpanded ? <ChevronUp className="h-4 w-4" /> : <ChevronDown className="h-4 w-4" />}
                            </Button>
                          ) : (
                            <span className="text-ink-subtle text-xs">—</span>
                          )}
                        </TableCell>
                      </TableRow>
                      {isExpanded && (
                        <TableRow className="bg-counter border-t-0">
                          <TableCell colSpan={5} className="p-3">
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-3 text-xs bg-paper rounded-lg border border-line p-3">
                              <div>
                                <span className="text-xs font-semibold text-ink-muted uppercase tracking-wider block mb-1">
                                  Previous State (Before)
                                </span>
                                {row.before ? (
                                  <pre className="p-2 rounded bg-counter font-mono text-xs text-ink overflow-x-auto">
                                    {JSON.stringify(row.before, null, 2)}
                                  </pre>
                                ) : (
                                  <span className="text-ink-subtle italic">None</span>
                                )}
                              </div>
                              <div>
                                <span className="text-xs font-semibold text-ink-muted uppercase tracking-wider block mb-1">
                                  New State (After)
                                </span>
                                {row.after ? (
                                  <pre className="p-2 rounded bg-counter font-mono text-xs text-ink overflow-x-auto">
                                    {JSON.stringify(row.after, null, 2)}
                                  </pre>
                                ) : (
                                  <span className="text-ink-subtle italic">None</span>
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
            <span className="text-xs text-ink-muted">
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
