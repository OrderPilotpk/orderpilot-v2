import { FinanceSectionHeader } from './FinanceSectionHeader';
import { PaygWhatsAppUsage } from './payg/PaygWhatsAppUsage';

/** WhatsApp Billing: observed usage and recorded Meta billing responsibility per restaurant number. Read-only. */
export function FinanceWhatsApp() {
  return (
    <div className="space-y-4">
      <FinanceSectionHeader title="WhatsApp Billing" purpose="What each restaurant's WhatsApp numbers sent, and who is recorded as paying Meta for it. Meta's own invoice is the source of truth." />
      <PaygWhatsAppUsage />
    </div>
  );
}
