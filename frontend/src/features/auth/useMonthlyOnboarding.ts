import { useCallback, useEffect, useState } from 'react';
import { onboardingApi, type PublicPayg, type PublicPlan } from '../../api/onboarding.api';

export interface MonthlyOnboardingState {
  /** True only when the backend says the monthly onboarding control is on. Until then (and on any failure) the sign-up is the plain one. */
  enabled: boolean;
  termsVersion: string | null;
  plans: PublicPlan[];
  /** The public PAYG option when the backend lists it (null otherwise, or when it cannot be read). */
  payg: PublicPayg | null;
  loading: boolean;
  loadError: boolean;
  refresh: () => Promise<void>;
}

/** Reads the public onboarding switch and, when it is on, the published public plans. Any failure leaves the sign-up unchanged. */
export function useMonthlyOnboarding(): MonthlyOnboardingState {
  const [enabled, setEnabled] = useState(false);
  const [termsVersion, setTermsVersion] = useState<string | null>(null);
  const [plans, setPlans] = useState<PublicPlan[]>([]);
  const [payg, setPayg] = useState<PublicPayg | null>(null);
  const [loading, setLoading] = useState(false);
  const [loadError, setLoadError] = useState(false);

  const load = useCallback(async () => {
    try {
      const config = await onboardingApi.getConfig();
      if (!config.monthly_onboarding_enabled) {
        setEnabled(false);
        return;
      }
      setLoading(true);
      const [list, paygOffer] = await Promise.all([
        onboardingApi.getPublicPlans(),
        // PAYG is an addition: if it cannot be read the monthly plans still work.
        Promise.resolve().then(() => onboardingApi.getPublicPayg()).catch(() => null),
      ]);
      setPlans(list);
      setPayg(paygOffer ?? null);
      setTermsVersion(config.pricing_terms_version);
      setLoadError(false);
      setEnabled(list.length > 0 || Boolean(paygOffer));
    } catch {
      setEnabled(false);
      setLoadError(true);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  return { enabled, termsVersion, plans, payg, loading, loadError, refresh: load };
}
