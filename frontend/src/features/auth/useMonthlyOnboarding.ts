import { useCallback, useEffect, useState } from 'react';
import { onboardingApi, type PublicPlan } from '../../api/onboarding.api';

export interface MonthlyOnboardingState {
  /** True only when the backend says the monthly onboarding control is on. Until then (and on any failure) the sign-up is the plain one. */
  enabled: boolean;
  termsVersion: string | null;
  plans: PublicPlan[];
  loading: boolean;
  loadError: boolean;
  refresh: () => Promise<void>;
}

/** Reads the public onboarding switch and, when it is on, the published public plans. Any failure leaves the sign-up unchanged. */
export function useMonthlyOnboarding(): MonthlyOnboardingState {
  const [enabled, setEnabled] = useState(false);
  const [termsVersion, setTermsVersion] = useState<string | null>(null);
  const [plans, setPlans] = useState<PublicPlan[]>([]);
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
      const list = await onboardingApi.getPublicPlans();
      setPlans(list);
      setTermsVersion(config.pricing_terms_version);
      setLoadError(false);
      setEnabled(list.length > 0);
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

  return { enabled, termsVersion, plans, loading, loadError, refresh: load };
}
