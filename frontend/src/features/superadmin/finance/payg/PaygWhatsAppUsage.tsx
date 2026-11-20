import { useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { formatInZone } from '../../../../lib/billingDisplay';
import { prepaidAdminApi, type WhatsAppNumberAdmin, type WhatsAppUsageIndex } from '../../api/prepaidAdminApi';
import { ownerLabel, shownDecimal, utcMonthPeriod, waCoverageInfo } from './paygDisplay';
import { Empty, ErrorBox, LoadingBlock, Pill, SectionCard } from './paygUi';

const detailLink = (id: string) => `/admin/finance/restaurants/${id}#whatsapp`;

const costText = (n: WhatsAppNumberAdmin): string => {
  const entries = Object.entries(n.cost.by_currency);
  if (entries.length === 0) return n.billable > 0 ? 'Not priced' : 'None';
  return entries.map(([currency, amount]) => `${currency} ${shownDecimal(amount)}`).join(' + ');
};
const ownersText = (n: WhatsAppNumberAdmin) => (n.owners_seen.length ? n.owners_seen.map(ownerLabel).join(', ') : 'None seen');

/**
 * Read-only cross-restaurant view of observed WhatsApp usage and ESTIMATED Meta cost. Nothing here is an invoice, a wallet charge, a
 * remaining allowance or verified billing ownership: those figures are not derivable from this evidence and are never shown.
 * Restaurants with no captured usage are absent from the server response and stay absent here (never shown as zero).
 */
export function PaygWhatsAppUsage() {
  const [offset, setOffset] = useState<0 | -1>(0);
  const period = useMemo(() => utcMonthPeriod(offset), [offset]);
  const q = useQuery({
    queryKey: ['payg-whatsapp-index', period.start, period.end],
    queryFn: () => prepaidAdminApi.whatsappUsageIndex(period),
    staleTime: 60_000, refetchOnWindowFocus: false,
  });

  return (
    <div className="space-y-4" data-testid="wa-index">
      <div className="flex flex-wrap items-center gap-2">
        <div role="group" aria-label="Reporting month (UTC)" className="inline-flex rounded-lg border border-slate-200 p-0.5">
          {([[0, 'This month'], [-1, 'Last month']] as const).map(([value, label]) => (
            <button key={value} type="button" aria-pressed={offset === value} onClick={() => setOffset(value)}
              className={`rounded-md px-3 py-1.5 text-sm font-medium ${offset === value ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}>{label}</button>
          ))}
        </div>
        <span className="text-sm text-slate-600" data-testid="wa-index-period">{period.label} (UTC calendar month)</span>
      </div>
      <p className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" role="note" data-testid="wa-index-note">
        Observed usage and estimated Meta cost from OrderPilot's rate card. Not an invoice and not verified against Meta; nothing here is charged to a restaurant wallet.
        Billing owners are what a SuperAdmin recorded, not verified with Meta. The 1,000 free-message allowance applies to eligible service messages per number and Meta
        month, so it is not shown as a remaining balance from this UTC evidence.
      </p>
      {q.isLoading && <LoadingBlock label="Loading WhatsApp usage…" />}
      {q.isError && <ErrorBox message="WhatsApp usage could not be loaded." onRetry={() => q.refetch()} />}
      {q.data && <Body data={q.data} />}
    </div>
  );
}

function Body({ data }: { data: WhatsAppUsageIndex }) {
  const cov = waCoverageInfo(data.evidence_coverage.status);
  const rows = data.restaurants;
  return (
    <>
      <div className="flex flex-wrap items-center gap-2 text-sm" data-testid="wa-index-coverage">
        <Pill tone={cov.tone} testId="wa-index-coverage-pill">{cov.label}</Pill>
        <span className="text-slate-600">{cov.explain}</span>
      </div>
      <p className="text-xs text-slate-500">Period {formatInZone(data.period.start, 'UTC')} → {formatInZone(data.period.end, 'UTC')} (end excluded).</p>
      {rows.length === 0 ? (
        <Empty testId="wa-index-empty">{cov.usable
          ? 'No restaurant has captured WhatsApp usage in this period. Restaurants without captured usage are not listed.'
          : `No usage to show. ${cov.explain}`}</Empty>
      ) : (
        <SectionCard title={`Restaurants with captured usage (${rows.length})`} description="One row per business number; numbers are never merged. Cost is shown per currency as estimated." testId="wa-index-table">
          <div className="hidden overflow-x-auto md:block">
            <table className="w-full text-left text-sm">
              <thead className="text-xs uppercase tracking-wider text-slate-500">
                <tr><th className="py-2 pr-3">Restaurant / number</th><th className="pr-3 text-right">Delivered</th><th className="pr-3 text-right">Service</th><th className="pr-3 text-right">Free</th><th className="pr-3 text-right">Billable</th><th className="pr-3 text-right">Unknown pricing</th><th className="pr-3">Estimated cost</th><th>Recorded owner</th></tr>
              </thead>
              <tbody>
                {rows.flatMap((r) => (r.numbers.length === 0 ? [null] : r.numbers).map((n, i) => (
                  <tr key={`${r.business.id}-${n?.phone_number_id ?? 'none'}`} className="border-t border-slate-100 align-top" data-testid="wa-index-row">
                    <td className="py-2 pr-3">
                      {i === 0 && <Link className="font-medium text-slate-900 underline-offset-2 hover:underline" to={detailLink(r.business.id)}>{r.business.name ?? 'Deleted restaurant'}</Link>}
                      <div className="font-mono text-xs text-slate-500">{n?.phone_number_id ?? 'No number'}</div>
                    </td>
                    {n ? (
                      <>
                        <td className="py-2 pr-3 text-right tabular-nums">{n.delivered}</td>
                        <td className="py-2 pr-3 text-right tabular-nums">{n.delivered_by_category?.service ?? 0}</td>
                        <td className="py-2 pr-3 text-right tabular-nums">{n.free}</td>
                        <td className="py-2 pr-3 text-right tabular-nums">{n.billable}</td>
                        <td className="py-2 pr-3 text-right tabular-nums">{n.unknown_pricing + n.conflicting_pricing}</td>
                        <td className="py-2 pr-3">{costText(n)} <span className="text-xs text-slate-500">estimate{n.cost.estimated_complete ? '' : ', incomplete'}</span></td>
                        <td className="py-2 text-xs">{ownersText(n)}</td>
                      </>
                    ) : <td colSpan={7} className="text-xs text-slate-500">No delivered usage recorded.</td>}
                  </tr>
                )))}
              </tbody>
            </table>
          </div>
          <ul className="space-y-3 md:hidden">
            {rows.map((r) => (
              <li key={r.business.id} className="rounded-lg border border-slate-200 p-3" data-testid="wa-index-card">
                <Link className="font-semibold text-slate-900 underline-offset-2 hover:underline" to={detailLink(r.business.id)}>{r.business.name ?? 'Deleted restaurant'}</Link>
                {r.numbers.map((n) => (
                  <dl key={n.phone_number_id} className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 border-t border-slate-100 pt-2 text-xs">
                    <dt className="col-span-2 break-all font-mono text-slate-500">{n.phone_number_id}</dt>
                    <dt className="text-slate-500">Delivered</dt><dd className="text-right tabular-nums">{n.delivered}</dd>
                    <dt className="text-slate-500">Service</dt><dd className="text-right tabular-nums">{n.delivered_by_category?.service ?? 0}</dd>
                    <dt className="text-slate-500">Free / billable</dt><dd className="text-right tabular-nums">{n.free} / {n.billable}</dd>
                    <dt className="text-slate-500">Unknown pricing</dt><dd className="text-right tabular-nums">{n.unknown_pricing + n.conflicting_pricing}</dd>
                    <dt className="text-slate-500">Estimated cost</dt><dd className="text-right">{costText(n)}{n.cost.estimated_complete ? '' : ' (incomplete)'}</dd>
                    <dt className="text-slate-500">Recorded owner</dt><dd className="text-right">{ownersText(n)}</dd>
                  </dl>
                ))}
              </li>
            ))}
          </ul>
          <p className="mt-3 text-xs text-slate-500">Free and billable counts are Meta's own classification of delivered messages. "Incomplete" means the estimate may be low (evidence gaps or unpriced messages). The server returns every restaurant with usage in one response and has no pagination.</p>
        </SectionCard>
      )}
    </>
  );
}
