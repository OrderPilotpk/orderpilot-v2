import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { authApi } from '../../api/auth.api';

/** The one optional e-mail a person can switch off: the getting-started emails. Billing, account and security emails have no switch. */
export function EmailPreferencesCard() {
  const queryClient = useQueryClient();
  const prefs = useQuery({ queryKey: ['email-preferences'], queryFn: () => authApi.getEmailPreferences(), staleTime: 60_000, refetchOnWindowFocus: false });
  const save = useMutation({
    mutationFn: (onboarding: boolean) => authApi.setEmailPreferences({ onboarding }),
    onSuccess: (data) => queryClient.setQueryData(['email-preferences'], data),
  });
  const on = prefs.data?.onboarding ?? true;

  return (
    <div className="mt-6 rounded-xl border border-line bg-paper p-6 sm:p-8 space-y-3" data-testid="email-preferences-card">
      <h2 className="text-base font-bold text-ink">Emails</h2>
      <label className="flex items-start gap-3 cursor-pointer">
        <input
          type="checkbox"
          className="mt-1 h-4 w-4 accent-[#15803D]"
          checked={on}
          disabled={prefs.isLoading || save.isPending}
          onChange={(e) => save.mutate(e.target.checked)}
          aria-label="Send me getting-started emails"
        />
        <span>
          <span className="block text-sm font-medium text-ink">Send me getting-started emails</span>
          <span className="block text-sm text-ink-muted">Short emails in your first week that help you get your first order. Billing, account and security emails are always sent.</span>
        </span>
      </label>
      {(prefs.isError || save.isError) && <p className="text-sm text-danger" role="alert">Your email setting could not be saved. Please try again.</p>}
    </div>
  );
}
