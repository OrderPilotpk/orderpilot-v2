import { useCallback, useEffect, useState } from 'react';
import { Loader2 } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { onboardingApi, type PendingTermsView, type TermsSummary } from '../../api/onboarding.api';
import { formatPrice } from '../superadmin/finance/plans/planLogic';

interface Props {
  /** The sign-up credentials the person just typed on the sign-in page (kept in memory only). */
  email: string;
  password: string;
}

const REASON_TEXT: Record<NonNullable<PendingTermsView['reason']>, string> = {
  model_changed: 'The OrderPilot team proposed a different way of billing your restaurant.',
  package_changed: 'The OrderPilot team proposed a different package for your restaurant.',
  terms_updated: 'The terms you accepted at sign-up have been updated.',
};

/** The terms as plain facts. Every figure is the server's own; nothing is computed or hardcoded here. */
export function termsLines(t: TermsSummary): string[] {
  if (t.model === 'payg') {
    const cap = t.max_fee_minor == null ? 'no per-order maximum' : `up to ${formatPrice(t.max_fee_minor)} per order`;
    return [
      `${t.commission_percent}% commission on each eligible order (${cap})`,
      `Prepaid wallet, minimum top-up ${t.minimum_topup_minor == null ? 'as shown in your account' : formatPrice(t.minimum_topup_minor)}`,
    ];
  }
  return [`${t.price_minor == null ? 'Price set by the plan' : `${formatPrice(t.price_minor)} per month`}${t.plan_version ? ` (version ${t.plan_version})` : ''}`];
}

function TermsColumn({ heading, terms, testId }: { heading: string; terms: TermsSummary | null; testId: string }) {
  return (
    <section aria-label={heading} data-testid={testId} className="rounded-lg border border-line bg-paper p-3.5">
      <h3 className="text-sm font-semibold text-ink-muted">{heading}</h3>
      {terms ? (
        <>
          <p className="mt-1 text-base font-semibold text-ink">{terms.model === 'payg' ? 'Pay-as-you-go' : terms.plan_name ?? 'Monthly plan'}</p>
          <ul className="mt-1 space-y-1 text-sm text-ink-muted">
            {termsLines(terms).map((line) => <li key={line}>{line}</li>)}
            <li>{terms.trial_days}-day free trial starts when you are approved</li>
          </ul>
        </>
      ) : (
        <p className="mt-1 text-sm text-ink-muted">Not recorded</p>
      )}
    </section>
  );
}

/**
 * Shown on the sign-in page while a restaurant is waiting for approval, only when the commercial model, package or pay-as-you-go terms
 * changed after the owner accepted them. The restaurant cannot be approved until the owner accepts the updated terms here. When nothing
 * changed this renders nothing.
 */
export function PendingTermsCard({ email, password }: Props) {
  const [view, setView] = useState<PendingTermsView | null>(null);
  const [agree, setAgree] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);

  const load = useCallback(async () => {
    try {
      setView(await onboardingApi.getPendingTerms(email, password));
    } catch {
      setView(null); // not the owner, or nothing to show: the plain "waiting for approval" message stays as it is
    }
  }, [email, password]);

  useEffect(() => { void load(); }, [load]);

  if (done) {
    return (
      <div role="status" data-testid="pending-terms-done" className="mb-5 rounded-lg border border-success/30 bg-success-soft p-3.5 text-sm text-ink">
        Thank you. Your acceptance is recorded. The OrderPilot team can now approve your restaurant, and your free trial starts then.
      </div>
    );
  }
  if (!view || !view.required || !view.fingerprint) return null;

  const accept = async () => {
    if (!agree || busy || !view.fingerprint) return;
    setBusy(true);
    setError(null);
    try {
      await onboardingApi.acceptPendingTerms(email, password, view.fingerprint);
      setDone(true);
    } catch (e: any) {
      if (e?.code === 'FRESH_CONSENT_STALE') {
        setAgree(false);
        setError('The terms changed while this page was open. Review the current terms below and accept again.');
        await load();
      } else {
        setError(e?.message || 'We could not record your acceptance. Try again in a minute.');
      }
    } finally {
      setBusy(false);
    }
  };

  const proposedName = view.proposed?.model === 'payg' ? 'pay-as-you-go' : view.proposed?.plan_name ?? 'the proposed plan';

  return (
    <section aria-labelledby="pending-terms-heading" data-testid="pending-terms-card" className="mb-5 space-y-3 rounded-xl border border-warning/40 bg-warning-soft p-4">
      <div>
        <h2 id="pending-terms-heading" className="text-base font-semibold text-ink">Please accept the updated terms</h2>
        <p className="mt-1 text-sm text-ink">
          {view.reason ? REASON_TEXT[view.reason] : 'Your terms changed.'} <strong className="font-semibold">{view.business.name}</strong> cannot be approved until you accept them.
        </p>
      </div>
      <div className="grid gap-3 sm:grid-cols-2">
        <TermsColumn heading="What you accepted" terms={view.previous} testId="terms-previous" />
        <TermsColumn heading="Updated terms" terms={view.proposed} testId="terms-proposed" />
      </div>
      {view.available === false ? (
        <p role="alert" className="text-sm text-danger">The proposed plan is no longer available. The OrderPilot team will propose new terms.</p>
      ) : (
        <>
          <label className="flex min-h-[44px] cursor-pointer items-start gap-3 text-sm text-ink">
            <input
              type="checkbox"
              checked={agree}
              onChange={(e) => setAgree(e.target.checked)}
              className="mt-0.5 h-5 w-5 shrink-0 rounded border-line-strong accent-accent focus-visible:ring-2 focus-visible:ring-accent"
              data-testid="pending-terms-accept-checkbox"
            />
            <span>I accept the updated terms ({proposedName}) shown above.</span>
          </label>
          {error && <p role="alert" className="text-sm text-danger" data-testid="pending-terms-error">{error}</p>}
          <Button type="button" onClick={accept} disabled={!agree || busy} className="h-11 w-full gap-2 sm:w-auto" data-testid="pending-terms-accept">
            {busy && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
            {busy ? 'Saving…' : 'Accept updated terms'}
          </Button>
        </>
      )}
    </section>
  );
}
