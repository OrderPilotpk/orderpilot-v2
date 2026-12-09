import type { PublicPlan } from '../../api/onboarding.api';
import { formatPrice } from '../superadmin/finance/plans/planLogic';

interface Props {
  plans: PublicPlan[];
  selectedSlug: string | null;
  onSelect: (slug: string) => void;
  consent: boolean;
  onConsent: (accepted: boolean) => void;
  /** Shown above the plans: a refused choice (changed price, missing choice or consent). */
  notice?: string | null;
}

/**
 * Sign-up plan choice (shown only while the backend says monthly onboarding is on). Native radios in a fieldset: arrow keys move the
 * choice, Space selects, and the consent checkbox names the plan, its version and the price. Only what the public plans API returns is
 * shown, so no unavailable feature is ever advertised.
 */
export function SignupPlanStep({ plans, selectedSlug, onSelect, consent, onConsent, notice }: Props) {
  const selected = plans.find((p) => p.slug === selectedSlug) ?? null;
  return (
    <fieldset className="space-y-4 border-t border-line pt-6" data-testid="signup-plan-step">
      <legend className="sr-only">Choose your plan</legend>
      <h2 className="text-base font-semibold text-ink" aria-hidden="true">Choose your plan</h2>
      <p className="text-sm text-ink-muted">No payment is needed during your 14-day free trial. Your plan starts when the trial ends.</p>
      {notice && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="signup-plan-notice">{notice}</p>}

      <div role="radiogroup" aria-label="Plans" className="grid gap-3 sm:grid-cols-2">
        {plans.map((plan) => {
          const checked = plan.slug === selectedSlug;
          const id = `plan-${plan.slug}`;
          return (
            <label
              key={plan.slug}
              htmlFor={id}
              className={`flex cursor-pointer flex-col gap-2 rounded-lg border p-4 focus-within:ring-2 focus-within:ring-accent ${checked ? 'border-accent bg-accent/5' : 'border-line'}`}
              data-testid={`plan-option-${plan.slug}`}
            >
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
                  <span className="block text-base font-semibold text-ink">{plan.name}{plan.is_recommended ? <span className="ml-2 text-sm font-normal text-accent">Recommended</span> : null}</span>
                  <span className="block text-base text-ink" data-testid={`plan-price-${plan.slug}`}>{formatPrice(plan.price.amount_minor)} per month</span>
                </span>
              </span>
              {plan.description && <span className="text-sm text-ink-muted">{plan.description}</span>}
              {plan.features.length > 0 && (
                <ul className="list-disc space-y-0.5 pl-9 text-sm text-ink-muted">
                  {plan.features.map((f) => <li key={f.key}>{f.label}</li>)}
                </ul>
              )}
            </label>
          );
        })}
      </div>

      {selected && (
        <div className="flex items-start gap-3">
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
