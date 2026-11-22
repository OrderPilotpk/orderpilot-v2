import { useQuery } from '@tanstack/react-query';
import { formatInZone } from '../../../../lib/billingDisplay';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import { prepaidAdminApi, type BillingConfigItem } from '../../api/prepaidAdminApi';
import { Empty, ErrorBox, LoadingBlock, Pill, SectionCard } from './paygUi';
import type { Tone } from './paygDisplay';

const STATE_TONE: Record<BillingConfigItem['state'], Tone> = { on: 'ok', off: 'neutral', value: 'info', not_configured: 'warn' };
const STATE_LABEL: Record<BillingConfigItem['state'], string> = { on: 'On', off: 'Off', value: 'Set', not_configured: 'Not configured' };

/**
 * Read-only Finance Settings sections (access policy, add-on catalog, rate card, technical flags). Nothing here changes a price, a catalog
 * version, a grace length or a flag: flags and policy values are deployment configuration and are only shown. A value that has not been
 * decided is shown as "Not configured", never as a made-up default. Commission pricing is edited under Commission Pricing (audited, scheduled).
 */

function ConfigRow({ item, showKey, testId }: { item: BillingConfigItem; showKey: boolean; testId: string }) {
  return (
    <li className="flex flex-wrap items-start justify-between gap-2 py-2 text-sm" data-testid={testId} data-key={showKey ? item.key : undefined} data-state={item.state}>
      <div className="min-w-0">
        <div className="font-medium text-slate-900">{item.label}</div>
        {showKey && <div className="font-mono text-[11px] text-slate-500">{item.key}</div>}
        {item.note && <p className="mt-0.5 text-xs text-slate-500">{item.note}</p>}
      </div>
      <div className="flex items-center gap-2">
        {item.kind === 'setting' && item.state === 'value' && <span className="text-xs text-slate-700">{String(item.value)}</span>}
        <Pill tone={STATE_TONE[item.state]}>{STATE_LABEL[item.state]}</Pill>
      </div>
    </li>
  );
}

/** The commercial access policy in plain words: what happens to ordering when a wallet runs out, and how long a grace period lasts. */
export function AccessPolicySection() {
  const config = useQuery({ queryKey: ['payg-config'], queryFn: prepaidAdminApi.config });
  const items = (config.data?.items ?? []).filter((item) => item.key.startsWith('COMMERCIAL_ACCESS_'));
  return (
    <SectionCard title="Commercial access policy" description="What happens to ordering when a restaurant's wallet runs out. Set by the platform deployment; shown here, not edited." testId="access-policy-section">
      {config.isLoading ? <LoadingBlock label="Loading policy…" />
        : config.isError || !config.data ? <ErrorBox message="The access policy could not be loaded." onRetry={() => config.refetch()} />
          : items.length === 0 ? <Empty testId="access-policy-empty">No access policy values reported.</Empty> : (
            <ul className="divide-y divide-slate-100">
              {items.map((item) => <ConfigRow key={item.key} item={item} showKey={false} testId="access-policy-item" />)}
            </ul>
          )}
    </SectionCard>
  );
}

/** Every server flag and policy value with its technical name. Collapsed by default: the names are for operators, not for daily work. */
export function TechnicalFlagsSection() {
  const config = useQuery({ queryKey: ['payg-config'], queryFn: prepaidAdminApi.config });
  return (
    <SectionCard title="Technical details" description="Read-only diagnostic flags as configured on the server. Secrets are never shown." testId="config-section">
      {config.isLoading ? <LoadingBlock label="Loading configuration…" />
        : config.isError || !config.data ? <ErrorBox message="The configuration could not be loaded." onRetry={() => config.refetch()} />
          : (
            <>
              <details data-testid="technical-details">
                <summary className="cursor-pointer text-sm font-medium text-slate-700">Show {config.data.items.length} flags and settings</summary>
                <ul className="mt-2 divide-y divide-slate-100">
                  {config.data.items.map((item) => <ConfigRow key={item.key} item={item} showKey testId="config-item" />)}
                </ul>
              </details>
              <dl className="mt-3 grid grid-cols-2 gap-3 text-xs md:grid-cols-4" data-testid="config-facts">
                <div><dt className="text-slate-500">Catalog versions</dt><dd className="font-semibold">{config.data.facts.addon_catalog_versions} ({config.data.facts.addon_catalog_versions_approved} approved)</dd></div>
                <div><dt className="text-slate-500">Add-ons sellable now</dt><dd className="font-semibold">{config.data.facts.addon_skus_sellable_now}</dd></div>
                <div><dt className="text-slate-500">Meta pass-through</dt><dd className="font-semibold">{config.data.facts.meta_pass_through === 'not_implemented' ? 'Not implemented' : config.data.facts.meta_pass_through}</dd></div>
                <div><dt className="text-slate-500">Automatic add-on renewal</dt><dd className="font-semibold">{config.data.facts.automatic_addon_renewal === 'not_implemented' ? 'Not implemented' : config.data.facts.automatic_addon_renewal}</dd></div>
              </dl>
              {config.data.notes.length > 0 && <ul className="mt-3 list-disc space-y-1 pl-5 text-xs text-slate-600">{config.data.notes.map((n) => <li key={n}>{n}</li>)}</ul>}
            </>
          )}
    </SectionCard>
  );
}

/** The add-on catalog (versioned, append-only) and which product features are core, add-on or unavailable. */
export function AddOnCatalogSection() {
  const catalog = useQuery({ queryKey: ['payg-catalog'], queryFn: prepaidAdminApi.catalog });
  return (
    <SectionCard title="Add-on and feature catalog" description="Versions are append-only. A price exists only if an approval reference was recorded." testId="catalog-section">
      {catalog.isLoading ? <LoadingBlock label="Loading catalog…" />
        : catalog.isError || !catalog.data ? <ErrorBox message="The catalog could not be loaded." onRetry={() => catalog.refetch()} />
          : (
            <>
              <p className="mb-2 text-xs text-slate-600" data-testid="addon-switch">Add-on purchases are {catalog.data.addon_purchases_enabled ? 'enabled' : 'switched off'}.</p>
              {catalog.data.versions.length === 0 ? <Empty testId="catalog-empty">No add-on price has been approved. Nothing is for sale.</Empty> : (
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[34rem] text-left text-xs" data-testid="catalog-table">
                    <caption className="sr-only">Add-on catalog versions</caption>
                    <thead className="text-slate-500"><tr>{['SKU', 'Version', 'Price', 'Period', 'Effective from', 'Status', 'Approval'].map((h) => <th key={h} scope="col" className="px-2 py-1.5 font-semibold">{h}</th>)}</tr></thead>
                    <tbody className="divide-y divide-slate-100">
                      {catalog.data.versions.map((v) => (
                        <tr key={`${v.sku}-${v.version}`}>
                          <td className="px-2 py-1.5 font-mono">{v.sku}</td>
                          <td className="px-2 py-1.5">v{v.version}</td>
                          <td className="px-2 py-1.5">{v.price_minor === null ? 'No price' : formatPkrMinor(v.price_minor)}</td>
                          <td className="px-2 py-1.5">{v.period_days === null ? '—' : `${v.period_days} days`}</td>
                          <td className="px-2 py-1.5">{v.effective_from ? formatInZone(v.effective_from, 'UTC') : '—'}</td>
                          <td className="px-2 py-1.5"><Pill tone={v.status === 'approved' ? 'ok' : 'neutral'}>{v.status}</Pill></td>
                          <td className="px-2 py-1.5 text-slate-500">{v.approval_reference ?? 'None recorded'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              <h4 className="mb-1 mt-4 text-xs font-semibold text-slate-700">Features</h4>
              <ul className="grid grid-cols-1 gap-1 text-xs text-slate-700 md:grid-cols-2">
                {catalog.data.features.map((f) => <li key={f.feature} className="flex justify-between rounded border border-slate-100 px-2 py-1"><span>{f.name}</span><span className="text-slate-500">{f.tier}</span></li>)}
              </ul>
            </>
          )}
    </SectionCard>
  );
}

/** The Meta rate card used for ESTIMATES only (Meta's own invoice is never read). */
export function WhatsAppRateCardSection() {
  const rates = useQuery({ queryKey: ['payg-whatsapp-rates'], queryFn: prepaidAdminApi.whatsappRates });
  return (
    <SectionCard title="WhatsApp rate card" description="Estimates only. Meta's own invoice is never read by OrderPilot, so nothing here is an invoiced amount." testId="rates-section">
      {rates.isLoading ? <LoadingBlock label="Loading rates…" />
        : rates.isError || !rates.data ? <ErrorBox message="The rate card could not be loaded." onRetry={() => rates.refetch()} />
          : rates.data.length === 0 ? <Empty testId="rates-empty">No Meta rates recorded; messages stay unpriced.</Empty> : (
            <div className="overflow-x-auto">
              <table className="w-full min-w-[30rem] text-left text-xs" data-testid="rates-table">
                <caption className="sr-only">WhatsApp rates</caption>
                <thead className="text-slate-500"><tr>{['Market', 'Category', 'Rate', 'Effective from', 'Source'].map((h) => <th key={h} scope="col" className="px-2 py-1.5 font-semibold">{h}</th>)}</tr></thead>
                <tbody className="divide-y divide-slate-100">
                  {rates.data.map((r) => (
                    <tr key={r.id}><td className="px-2 py-1.5">{r.market}</td><td className="px-2 py-1.5">{r.category}</td><td className="px-2 py-1.5">{r.rate} {r.currency}</td><td className="px-2 py-1.5">{formatInZone(r.effective_from, 'UTC')}</td><td className="px-2 py-1.5 text-slate-500">{r.source_reference}</td></tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
    </SectionCard>
  );
}
