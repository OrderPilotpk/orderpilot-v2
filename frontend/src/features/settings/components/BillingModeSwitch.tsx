import { useState } from 'react';
import { useAccessStatus } from '../../../hooks/useAccessStatus';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { BillingUsageSettings } from './BillingUsageSettings';
import { WalletBillingSettings } from './WalletBillingSettings';

/**
 * Chooses the billing screen from the restaurant's verified billing mode: a prepaid restaurant gets the wallet, a weekly one keeps
 * the statements screen. When the mode is not known it shows neither (a prepaid top-up must never go through the statement
 * payment API, and a weekly restaurant must not be shown a wallet), only a retry.
 */
export function BillingModeSwitch() {
  const { access, refresh } = useAccessStatus();
  const [retrying, setRetrying] = useState(false);
  const [failed, setFailed] = useState(false);

  if (!access) {
    return (
      <Card className="p-6 rounded-2xl border border-slate-200 bg-white space-y-3" role="alert">
        <p className="text-sm text-slate-700">
          Your billing status is temporarily unavailable.{failed ? ' It could not be refreshed just now.' : ''}
        </p>
        <Button
          variant="outline"
          disabled={retrying}
          onClick={async () => {
            setRetrying(true);
            setFailed(false);
            try {
              await refresh();
            } catch {
              setFailed(true);
            } finally {
              setRetrying(false);
            }
          }}
        >
          Try again
        </Button>
      </Card>
    );
  }

  return access.billing_mode === 'prepaid' ? <WalletBillingSettings /> : <BillingUsageSettings />;
}
