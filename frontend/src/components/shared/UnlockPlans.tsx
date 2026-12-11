import { useState } from 'react';
import { CheckCircle2, Sparkles } from 'lucide-react';
import { Button } from '../ui/button';
import { PREMIUM_FEATURE_BENEFITS, type PremiumFeature } from '../../lib/premiumAccess';
import { ChangePlanDialog } from './ChangePlanDialog';

/**
 * Shown under a locked feature of a monthly restaurant whose plan simply does not include it: what the feature gives, and a Change plan
 * button that opens every published plan (read live, so a new package appears by itself). Choosing one is a request OrderPilot decides;
 * the move happens at the next renewal.
 */
export function UnlockPlans({ feature }: { feature: PremiumFeature }) {
  const [open, setOpen] = useState(false);
  const benefits = PREMIUM_FEATURE_BENEFITS[feature] ?? [];

  return (
    <div className="space-y-3" data-testid="unlock-plans">
      {benefits.length > 0 && (
        <ul className="space-y-1.5 text-sm text-ink" data-testid="feature-benefits">
          {benefits.map((b) => (
            <li key={b} className="flex items-start gap-2"><CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-accent" aria-hidden="true" /><span>{b}</span></li>
          ))}
        </ul>
      )}
      <Button className="min-h-11" onClick={() => setOpen(true)} data-testid="change-plan-open">
        <Sparkles className="h-4 w-4" aria-hidden="true" />
        Change plan
      </Button>
      <ChangePlanDialog open={open} onOpenChange={setOpen} feature={feature} />
    </div>
  );
}
