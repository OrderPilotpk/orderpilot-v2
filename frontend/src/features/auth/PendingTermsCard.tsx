import { useCallback, useEffect, useRef, useState } from 'react';
import { Loader2 } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { onboardingApi, type PendingTermsView, type TermsSummary } from '../../api/onboarding.api';
import { formatPrice } from '../superadmin/finance/plans/planLogic';

interface Props {
  /** The sign-up credentials the person just typed on the sign-in page (kept in memory only). */
  email: string;
  password: string;
  /** Called with the name of the restaurant whose terms are shown (null when none is). */
  onSelected?: (name: string | null) => void;
}

const REASON_TEXT: Record<NonNullable<PendingTermsView['reason']>, string> = {
  model_changed: 'The OrderPilot team proposed a different way of billing your restaurant.',
  package_changed: 'The OrderPilot team proposed a different package for your restaurant.',
  terms_updated: 'The terms you accepted at sign-up have been updated.',
  pricing_text_changed: 'The pricing terms you agreed to at sign-up have been revised.',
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
export function PendingTermsCard({ email, password, onSelected }: Props) {
  const [view, setView] = useState<PendingTermsView | null>(null);
  const [agree, setAgree] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);
  // Several of the owner's restaurants are waiting: they choose which one (the server never picks for them).
  const [choices, setChoices] = useState<Array<{ id: string; name: string }> | null>(null);
  const [businessId, setBusinessId] = useState<string | undefined>(undefined);
  const listHeading = useRef<HTMLHeadingElement>(null);
  const cardHeading = useRef<HTMLHeadingElement>(null);
  const doneNote = useRef<HTMLDivElement>(null);

  // Keyboard users: focus follows the screen that appears (the list, then the chosen restaurant's terms, then the list again on return).
  useEffect(() => { if (choices && !view) listHeading.current?.focus(); }, [choices, view]);
  useEffect(() => { if (view?.required && businessId) cardHeading.current?.focus(); }, [view, businessId]);
  useEffect(() => { if (done) doneNote.current?.focus(); }, [done]);
  // Tell the page which restaurant's terms are on screen, so the notice above always names that one (or none while choosing).
  useEffect(() => { onSelected?.(view?.required ? view.business.name : null); }, [view, onSelected]);
  const backToList = () => { setView(null); setAgree(false); setError(null); setBusinessId(undefined); };

  const load = useCallback(async () => {
    try {
      setChoices(null);
      setView(await onboardingApi.getPendingTerms(email, password, businessId));
    } catch (e: any) {
      setView(null); // not the owner, or nothing to show: the plain "waiting for approval" message stays as it is
      if (e?.code === 'BUSINESS_SELECTION_REQUIRED' && Array.isArray(e?.details?.businesses)) setChoices(e.details.businesses);
    }
  }, [email, password, businessId]);

  useEffect(() => { void load(); }, [load]);

  if (done) {
    return (
      <div role="status" ref={doneNote} tabIndex={-1} data-testid="pending-terms-done" className="mb-5 rounded-lg border border-success/30 bg-success-soft p-3.5 text-sm text-ink outline-none">
        Thank you. Your acceptance is recorded. The OrderPilot team can now approve your restaurant, and your free trial starts then.
      </div>
    );
  }
  if (choices && !view) {
    return (
      <section aria-labelledby="pending-choose-heading" data-testid="pending-terms-choose" className="mb-5 space-y-2 rounded-xl border border-line bg-paper p-4">
        <h2 id="pending-choose-heading" ref={listHeading} tabIndex={-1} className="text-base font-semibold text-ink outline-none">Choose a restaurant</h2>
        <p className="text-sm text-ink-muted">More than one of your restaurants is waiting for approval. Choose the one whose terms you want to review.</p>
        <ul className="space-y-2">
          {choices.map((c) => (
            <li key={c.id}>
              <Button type="button" variant="outline" className="h-11 w-full justify-start sm:w-auto" onClick={() => setBusinessId(c.id)} data-testid={`pending-choose-${c.id}`}>{c.name}</Button>
            </li>
          ))}
        </ul>
      </section>
    );
  }
  if (!view || !view.required || !view.fingerprint) return null;

  const accept = async () => {
    if (!agree || busy || !view.fingerprint) return;
    setBusy(true);
    setError(null);
    try {
      await onboardingApi.acceptPendingTerms(email, password, view.fingerprint, businessId);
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
    <section aria-labelledby="pending-terms-heading" data-testid="pending-terms-card" onKeyDown={(e) => { if (e.key === 'Escape' && businessId && !busy) backToList(); }} className="mb-5 space-y-3 rounded-xl border border-warning/40 bg-warning-soft p-4">
      <div>
        <h2 id="pending-terms-heading" ref={cardHeading} tabIndex={-1} className="text-base font-semibold text-ink outline-none">Please accept the updated terms</h2>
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
      {businessId && (
        <Button type="button" variant="ghost" onClick={backToList} disabled={busy} className="h-11 w-full sm:w-auto" data-testid="pending-terms-back">Choose a different restaurant</Button>
      )}
    </section>
  );
}
