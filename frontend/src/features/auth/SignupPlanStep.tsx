import { Check, CheckCircle2 } from 'lucide-react';
import type { PublicPayg, PublicPlan } from '../../api/onboarding.api';
import { formatPrice } from '../superadmin/finance/plans/planLogic';

interface Props {
  plans: PublicPlan[];
  selectedSlug: string | null;
  onSelect: (slug: string) => void;
  consent: boolean;
  onConsent: (accepted: boolean) => void;
  /** The public pay-as-you-go option, listed next to the monthly plans when the backend offers it. */
  payg?: PublicPayg | null;
  paygSelected?: boolean;
  onSelectPayg?: () => void;
  /** Shown above the plans: a refused choice (changed price, missing choice or consent). */
  notice?: string | null;
}

/**
 * Sign-up plan choice (shown only while the backend says monthly onboarding is on). Native radios in a fieldset: arrow keys move the
 * choice, Space selects, and the consent checkbox names the plan, its version and the price. Only what the public plans API returns is
 * shown, so no unavailable feature is ever advertised.
 */
export function paygTermsText(p: PublicPayg): string {
  const cap = p.max_fee_minor === null ? 'with no per-order maximum' : `up to ${formatPrice(p.max_fee_minor)} per order`;
  return `${p.commission_percent}% commission on each eligible order (${cap}), prepaid wallet, minimum top-up ${formatPrice(p.minimum_topup_minor)}`;
}

/** A plan card: the chosen one has the accent ring, a tinted background and a check in its corner, so the choice is clear at a glance. */
function cardClass(selected: boolean): string {
  return [
    'relative flex cursor-pointer flex-col gap-3 rounded-xl border p-4 transition-[box-shadow,background-color,border-color] focus-within:ring-2 focus-within:ring-accent focus-within:ring-offset-2',
    selected ? 'border-accent bg-accent-soft/40 shadow-sm ring-2 ring-accent' : 'border-line bg-paper hover:border-line-strong hover:bg-counter/50',
  ].join(' ');
}

function SelectedBadge() {
  return (
    <span className="absolute right-3 top-3 flex h-6 w-6 items-center justify-center rounded-full bg-accent text-white" aria-hidden="true">
      <Check className="h-3.5 w-3.5" strokeWidth={3} />
    </span>
  );
}

export function SignupPlanStep({ plans, selectedSlug, onSelect, consent, onConsent, notice, payg, paygSelected = false, onSelectPayg }: Props) {
  const selected = paygSelected ? null : plans.find((p) => p.slug === selectedSlug) ?? null;
  return (
    <fieldset className="space-y-4 [&>legend+*]:!mt-0" data-testid="signup-plan-step">
      <legend className="sr-only">Choose your plan</legend>
      <div>
        <h3 className="text-base font-semibold text-ink" aria-hidden="true">Choose your plan</h3>
        <p className="mt-0.5 text-sm text-ink-muted">No payment during the 14-day free trial.</p>
      </div>
      {notice && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="signup-plan-notice">{notice}</p>}

      <div role="radiogroup" aria-label="Plans" className={`grid gap-3 pt-2 ${plans.length + (payg && onSelectPayg ? 1 : 0) >= 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2'}`}>
        {plans.map((plan) => {
          const checked = plan.slug === selectedSlug;
          const id = `plan-${plan.slug}`;
          return (
            <label
              key={plan.slug}
              htmlFor={id}
              className={cardClass(checked)}
              data-testid={`plan-option-${plan.slug}`}
              data-selected={checked || undefined}
            >
              {checked && <SelectedBadge />}
              {plan.is_recommended ? <span className="absolute -top-2.5 left-4 rounded-full bg-accent px-2 py-0.5 text-[11px] font-semibold text-white">Recommended</span> : null}
              <span className="flex items-start gap-3">
                <input
                  id={id}
                  type="radio"
                  name="plan"
                  value={plan.slug}
                  checked={checked}
                  onChange={() => onSelect(plan.slug)}
                  className="mt-1 h-5 w-5 shrink-0 accent-accent"
                />
                <span className="min-w-0">
                  <span className="block pr-7 text-base font-semibold text-ink">{plan.name}</span>
                </span>
              </span>
              <span className="block text-ink" data-testid={`plan-price-${plan.slug}`}><span className="text-2xl font-bold tracking-tight tabular-nums">{formatPrice(plan.price.amount_minor)}</span>{' '}<span className="block text-sm text-ink-muted">per month</span></span>
              {plan.description && <span className="text-sm text-ink-muted">{plan.description}</span>}
              {plan.features.length > 0 && (
                <ul className="space-y-1.5 border-t border-line pt-3 text-sm text-ink">
                  {plan.features.map((f) => <li key={f.key} className="flex items-start gap-2"><CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-accent" aria-hidden="true" /><span>{f.label}</span></li>)}
                </ul>
              )}
            </label>
          );
        })}
        {payg && onSelectPayg && (
          <label
            htmlFor="plan-payg"
            className={cardClass(paygSelected)}
            data-testid="plan-option-payg"
            data-selected={paygSelected || undefined}
          >
            {paygSelected && <SelectedBadge />}
            <span className="flex items-start gap-3">
              <input id="plan-payg" type="radio" name="plan" value="payg" checked={paygSelected} onChange={onSelectPayg} className="mt-1 h-5 w-5 shrink-0 accent-accent" />
              <span className="min-w-0">
                <span className="block pr-7 text-base font-semibold text-ink">Pay as you go</span>
              </span>
            </span>
            <span className="block text-ink" data-testid="payg-terms">
              <span className="text-2xl font-bold tracking-tight tabular-nums">{payg.commission_percent}%</span>{' '}
              <span className="block text-sm text-ink-muted">per eligible order</span>
              <span className="sr-only">: {paygTermsText(payg)}</span>
            </span>
            <span className="text-sm text-ink-muted">{payg.max_fee_minor !== null ? `Up to ${formatPrice(payg.max_fee_minor)} per order · ` : ''}Prepaid wallet</span>
          </label>
        )}
      </div>

      {paygSelected && payg && (
        <div className="flex items-start gap-3 rounded-xl border border-accent/30 bg-accent-soft/30 p-4">
          <input id="plan-consent" type="checkbox" checked={consent} onChange={(e) => onConsent(e.target.checked)} className="mt-0.5 h-5 w-5 shrink-0 rounded border-line-strong accent-accent focus-visible:ring-2 focus-visible:ring-accent" />
          <label htmlFor="plan-consent" className="cursor-pointer select-none text-base text-ink" data-testid="plan-consent-label">
            I accept pay as you go: {paygTermsText(payg)}, starting after my free trial.
          </label>
        </div>
      )}

      {selected && (
        <div className="flex items-start gap-3 rounded-xl border border-accent/30 bg-accent-soft/30 p-4">
          <input
            id="plan-consent"
            type="checkbox"
            checked={consent}
            onChange={(e) => onConsent(e.target.checked)}
            className="mt-0.5 h-5 w-5 shrink-0 rounded border-line-strong accent-accent focus-visible:ring-2 focus-visible:ring-accent"
          />
          <label htmlFor="plan-consent" className="cursor-pointer select-none text-base text-ink" data-testid="plan-consent-label">
            I accept the {selected.name} plan, version {selected.version}, at {formatPrice(selected.price.amount_minor)} per month, starting after my free trial.
          </label>
        </div>
      )}
    </fieldset>
  );
}
