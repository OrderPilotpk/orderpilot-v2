import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { formatInZone } from '../../../lib/billingDisplay';
import { subscriptionBillingApi, type OwnerSubscription } from './subscriptionBillingApi';

/**
 * Stop or resume renewal. Cancelling is always at the end of the paid period (never immediate, never a refund), so the restaurant keeps
 * everything it has paid for. It can be taken back until then. Owner only; not offered once the subscription has ended.
 */
export function ManageSubscriptionCard({ sub, workspaceId, timezone, servicingOff }: { sub: OwnerSubscription; workspaceId: string | null; timezone: string; servicingOff: boolean }) {
  const queryClient = useQueryClient();
  const [open, setOpen] = useState(false);
  const refresh = (data: unknown) => { queryClient.setQueryData(['subscription-overview', workspaceId], data); queryClient.invalidateQueries({ queryKey: ['subscription-invoices', workspaceId] }); };
  const cancel = useMutation({ mutationFn: subscriptionBillingApi.cancelSubscription, onSuccess: (d) => { refresh(d); setOpen(false); } });
  const resume = useMutation({ mutationFn: subscriptionBillingApi.resumeSubscription, onSuccess: refresh });

  // The paid period has already ended in grace too: "keeps working until <a past date>" would be false, so nothing is offered there either.
  if (sub.state === 'cancelled' || sub.state === 'expired' || sub.state === 'grace') return null;
  const until = sub.covered_until ? formatInZone(sub.covered_until, timezone) : 'the end of your paid period';
  const title = servicingOff ? 'Changes to your subscription are temporarily unavailable.' : undefined;

  return (
    <Card className="p-4 sm:p-5 rounded-xl space-y-3" data-testid="manage-subscription-card" aria-labelledby="manage-subscription-heading">
      <h2 id="manage-subscription-heading" className="text-base font-semibold text-ink sm:text-lg">Cancel or resume renewal</h2>
      {sub.cancel_at_period_end ? (
        <>
          <p className="text-sm text-ink-muted">Your subscription will not renew. Everything you have paid for stays available until <strong className="text-ink">{until}</strong>.</p>
          <Button type="button" variant="outline" className="min-h-11" disabled={servicingOff || resume.isPending} title={title} onClick={() => resume.mutate()} data-testid="resume-subscription">
            {resume.isPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}Keep my subscription
          </Button>
          {resume.isError && <p role="alert" className="text-sm text-danger">We could not resume it. Please try again.</p>}
        </>
      ) : (
        <>
          <p className="text-sm text-ink-muted">You can stop renewal at any time. Your plan keeps working until <strong className="text-ink">{until}</strong>; nothing ends sooner and no further invoice is raised.</p>
          <Button type="button" variant="outline" className="min-h-11" disabled={servicingOff} title={title} onClick={() => setOpen(true)} data-testid="cancel-subscription">Cancel subscription</Button>
        </>
      )}
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent data-testid="cancel-subscription-dialog">
          <DialogHeader>
            <DialogTitle>Cancel your subscription?</DialogTitle>
            <DialogDescription>Your subscription will stop renewing and end on {until}. Until then everything in your plan keeps working. Payments already made are not refunded, and you can keep the subscription any time before it ends.</DialogDescription>
          </DialogHeader>
          {cancel.isError && <p role="alert" className="text-sm text-danger">We could not cancel it. Please try again.</p>}
          <DialogFooter>
            <Button type="button" variant="outline" className="min-h-11" onClick={() => setOpen(false)}>Keep my subscription</Button>
            <Button type="button" variant="destructive" className="min-h-11" disabled={cancel.isPending} onClick={() => cancel.mutate()} data-testid="confirm-cancel-subscription">
              {cancel.isPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}Cancel at period end
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
