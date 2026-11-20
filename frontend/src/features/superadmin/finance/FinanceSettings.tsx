import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { LegacyWeeklyPolicySection } from './LegacyWeeklyPolicySection';
import { PaygPricingSection } from './PaygPricingSection';
import { PolicyHistorySection } from './PolicyHistorySection';
import { WalletFundingSection } from './WalletFundingSection';
import { AccessPolicySection, AddOnCatalogSection, TechnicalFlagsSection, WhatsAppRateCardSection } from './payg/PaygPricingFeatures';

export const SETTINGS_SECTIONS = [
  { id: 'pricing', label: 'Commission Pricing', hint: 'Platform commission, per-order maximum, versions' },
  { id: 'funding', label: 'Wallet Funding', hint: 'Minimum top-up, receiving accounts, payment methods' },
  { id: 'access', label: 'Access & Features', hint: 'Access policy, add-on catalog, feature availability' },
  { id: 'advanced', label: 'Advanced & Legacy', hint: 'Weekly billing rules, technical flags, rate card, policy history' },
] as const;
export type SettingsSectionId = (typeof SETTINGS_SECTIONS)[number]['id'];

const settingsHref = (id: SettingsSectionId) => `/admin/finance?section=settings&s=${id}`;

/** Per-restaurant exposure limits and ordering restrictions live on the restaurant's profile, not in platform settings. */
function AccountLimitsPointer() {
  return (
    <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-600" data-testid="settings-account-limits-pointer">
      Account limits and collection protection are set per restaurant, from the restaurant&apos;s profile under{' '}
      <Link className="font-medium text-emerald-700 hover:underline" to="/admin/finance?section=restaurants">Restaurants</Link>.
    </p>
  );
}

/**
 * Finance Settings: four focused sections behind one simple list (left rail on wider screens, a select on phones). The section is the
 * `s` URL parameter; there is nothing nested below it. Every editor keeps its own validation, reason requirement and audit trail.
 */
export function FinanceSettings() {
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const raw = params.get('s');
  const active: SettingsSectionId = SETTINGS_SECTIONS.some((s) => s.id === raw) ? (raw as SettingsSectionId) : 'pricing';
  const current = SETTINGS_SECTIONS.find((s) => s.id === active)!;

  return (
    <div className="space-y-4" data-testid="finance-settings">
      <FinanceSectionHeader title="Finance Settings" purpose="Pricing, wallet funding and policies. Every change asks for a reason and is recorded in the policy history." />
      <div className="grid gap-5 xl:grid-cols-[14rem_minmax(0,1fr)]">
        <nav aria-label="Settings sections" className="xl:sticky xl:top-4 xl:self-start">
          <label className="block xl:hidden">
            <span className="sr-only">Settings section</span>
            <select
              aria-label="Settings section"
              data-testid="settings-select"
              value={active}
              onChange={(event) => navigate(settingsHref(event.target.value as SettingsSectionId))}
              className="w-full rounded-xl border bg-white px-3 py-2 text-sm font-medium"
            >
              {SETTINGS_SECTIONS.map((s) => <option key={s.id} value={s.id}>{s.label}</option>)}
            </select>
          </label>
          <ul className="hidden space-y-1 xl:block" data-testid="settings-rail">
            {SETTINGS_SECTIONS.map((s) => (
              <li key={s.id}>
                <Link
                  to={settingsHref(s.id)}
                  aria-current={s.id === active ? 'page' : undefined}
                  data-testid={`settings-nav-${s.id}`}
                  className={`block rounded-lg px-3 py-2 text-sm ${s.id === active ? 'bg-slate-900 font-semibold text-white' : 'text-slate-700 hover:bg-slate-100'}`}
                >
                  {s.label}
                  <span className={`block text-[11px] font-normal ${s.id === active ? 'text-slate-300' : 'text-slate-500'}`}>{s.hint}</span>
                </Link>
              </li>
            ))}
          </ul>
        </nav>

        <div className="min-w-0 space-y-5" data-testid={`settings-section-${active}`} aria-label={current.label}>
          {active === 'pricing' && (
            <>
              <PaygPricingSection />
              <AccountLimitsPointer />
            </>
          )}
          {active === 'funding' && <WalletFundingSection />}
          {active === 'access' && (
            <>
              <AccessPolicySection />
              <AddOnCatalogSection />
            </>
          )}
          {active === 'advanced' && (
            <>
              <LegacyWeeklyPolicySection />
              <WhatsAppRateCardSection />
              <TechnicalFlagsSection />
              <PolicyHistorySection />
              <AccountLimitsPointer />
            </>
          )}
        </div>
      </div>
    </div>
  );
}
