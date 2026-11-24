import { useQuery } from '@tanstack/react-query';
import { Link } from 'react-router-dom';
import { commercialBillingAdminApi, formatAccountLimitMoney, type CommercialReceivingAccountMethod } from '../api/commercialBillingAdminApi';
import { Pill, SectionCard } from './payg/paygUi';
import { ReceivingAccountsSection } from './ReceivingAccountsSection';

const METHOD_LABEL: Record<string, string> = { bank_transfer: 'Bank transfer', raast: 'Raast', easypaisa: 'Easypaisa', jazzcash: 'JazzCash' };
const methodLabel = (method: CommercialReceivingAccountMethod | string) => METHOD_LABEL[method] ?? method;

/**
 * Wallet Funding: how a restaurant can put money into its wallet. The smallest top-up is part of the platform pay-as-you-go terms (one
 * audited version with the commission), so it is shown here and edited in Commission Pricing; the receiving accounts are managed here.
 */
export function WalletFundingSection() {
  const pricing = useQuery({ queryKey: ['commercial-setup-payg-pricing'], queryFn: () => commercialBillingAdminApi.paygPricing() });
  const accounts = useQuery({ queryKey: ['commercial-setup-receiving-accounts'], queryFn: () => commercialBillingAdminApi.receivingAccounts() });

  const activeMethods = accounts.data ? Array.from(new Set(accounts.data.filter((a) => a.is_active).map((a) => a.method))) : null;

  return (
    <div className="space-y-5" data-testid="wallet-funding">
      <SectionCard title="Smallest wallet top-up" description="Applies to top-up claims submitted after the version starts." testId="funding-minimum">
        {pricing.isLoading ? <p className="text-sm text-ink-muted">Loading…</p>
          : pricing.isError || !pricing.data ? <p role="alert" className="text-sm text-danger">The minimum top-up could not be loaded.</p>
            : (
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="text-2xl font-bold text-ink" data-testid="funding-minimum-value">{formatAccountLimitMoney(pricing.data.current.minimum_topup_minor, 'PKR')}</p>
                <p className="text-xs text-ink-muted">It changes together with the commission as one audited version. <Link className="font-medium text-accent-strong hover:underline" to="/admin/finance?section=settings&s=pricing" data-testid="funding-to-pricing">Change it in Commission Pricing</Link></p>
              </div>
            )}
      </SectionCard>

      <SectionCard title="Payment methods offered to restaurants" description="A method is offered for a new top-up only while at least one receiving account of that method is active." testId="funding-methods">
        {accounts.isLoading ? <p className="text-sm text-ink-muted">Loading…</p>
          : accounts.isError || activeMethods === null ? <p role="alert" className="text-sm text-danger">The receiving accounts could not be loaded.</p>
            : activeMethods.length === 0 ? <p className="text-sm text-warning" data-testid="funding-methods-none">No receiving account is active, so restaurants cannot start a top-up.</p>
              : <div className="flex flex-wrap gap-2" data-testid="funding-methods-list">{activeMethods.map((m) => <Pill key={m} tone="ok">{methodLabel(m)}</Pill>)}</div>}
      </SectionCard>

      <ReceivingAccountsSection />
    </div>
  );
}
