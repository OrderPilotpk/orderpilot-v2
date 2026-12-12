import { useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { ApiError } from '../../../api/http';
import { formatInZone } from '../../../lib/billingDisplay';
import { subscriptionBillingApi } from './subscriptionBillingApi';

function newKey(): string {
  return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : `mt_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

/**
 * Leave the monthly plan for pay-as-you-go. It never switches early and never migrates automatically: the owner asks, Laravel checks
 * readiness (the same checks as the SuperAdmin path), and the change happens at the end of the period already paid. Orders, wallet and
 * billing history are kept. Shown only while the server says transitions are available (or one is already pending). Owner only.
 */
export function ModelTransitionCard({ workspaceId, timezone }: { workspaceId: string | null; timezone: string }) {
  const queryClient = useQueryClient();
  const key = ['model-transition', workspaceId];
  const state = useQuery({ queryKey: key, queryFn: subscriptionBillingApi.getModelTransition, enabled: Boolean(workspaceId) });
  const [open, setOpen] = useState(false);
  const [consent, setConsent] = useState(false);
  const idemKey = useRef<string | null>(null);
  const invalidate = () => queryClient.invalidateQueries({ queryKey: key });
  const request = useMutation({
    mutationFn: () => subscriptionBillingApi.requestModelTransition((idemKey.current ??= newKey()), state.data?.payg_terms_version ?? ''),
    onSuccess: () => { idemKey.current = null; setOpen(false); setConsent(false); void invalidate(); },
  });
  const withdraw = useMutation({ mutationFn: (id: string) => subscriptionBillingApi.withdrawModelTransition(id), onSuccess: () => void invalidate() });

  const data = state.data;
  if (!data || (!data.enabled && !data.pending)) return null;
  const when = formatInZone(data.pending?.effective_at ?? data.effective_at, timezone);
  const readiness = data.readiness;
  const errorText = request.error instanceof ApiError && request.error.status === 409 ? 'This change cannot be requested right now. Check the items listed above and try again.' : 'We could not send your request. Please try again.';

  return (
    <Card className="p-4 sm:p-5 rounded-xl space-y-3" data-testid="model-transition-card" aria-labelledby="model-transition-heading">
      <h2 id="model-transition-heading" className="text-base font-semibold text-ink sm:text-lg">Switch to pay-as-you-go</h2>
      {data.pending ? (
        <>
          <p className="text-sm text-ink" role="status" data-testid="model-transition-pending">
            {data.pending.status === 'scheduled'
              ? `Your restaurant will move to pay-as-you-go on ${when || 'the end of your paid period'}. Until then your monthly plan works as usual.`
              : 'Your request to switch to pay-as-you-go is waiting for OrderPilot to review it. Your monthly plan keeps working and nothing has changed.'}
          </p>
          <Button type="button" variant="outline" className="min-h-11" disabled={withdraw.isPending} onClick={() => withdraw.mutate(data.pending!.id)} data-testid="model-transition-withdraw">
            {withdraw.isPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}Keep my monthly plan
          </Button>
          {withdraw.isError && <p role="alert" className="text-sm text-danger">We could not withdraw the request. Please try again.</p>}
        </>
      ) : (
        <>
          <p className="text-sm text-ink-muted">
            You can ask to move from your monthly plan to pay-as-you-go billing. Nothing changes now: your plan keeps working until{' '}
            <strong className="text-ink">{when || 'the end of your paid period'}</strong>. Your orders, wallet and billing history are kept, and OrderPilot does not move you automatically.
          </p>
          {readiness && readiness.blockers.length > 0 && (
            <div role="status" className="rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-ink" data-testid="model-transition-blockers">
              <p className="font-medium">This cannot be requested yet:</p>
              <ul className="mt-1 list-disc space-y-0.5 pl-5">{readiness.blockers.map((b) => <li key={b.code}>{b.message}</li>)}</ul>
            </div>
          )}
          {readiness && readiness.advisories.length > 0 && (
            <ul className="list-disc space-y-0.5 pl-5 text-sm text-ink-muted" data-testid="model-transition-advisories">{readiness.advisories.map((b) => <li key={b.code}>{b.message}</li>)}</ul>
          )}
          <Button type="button" variant="outline" className="min-h-11" disabled={!readiness?.eligible} onClick={() => { setConsent(false); request.reset(); setOpen(true); }} data-testid="model-transition-open">Request the switch</Button>
        </>
      )}
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent data-testid="model-transition-dialog">
          <DialogHeader>
            <DialogTitle>Switch to pay-as-you-go?</DialogTitle>
            <DialogDescription>Your monthly plan ends on {when || 'the end of your paid period'} and your restaurant then moves to pay-as-you-go billing. Payments already made are not refunded. You can withdraw this request any time before then.</DialogDescription>
          </DialogHeader>
          <label className="flex items-start gap-2 text-sm text-ink">
            <input type="checkbox" className="mt-1 h-4 w-4" checked={consent} onChange={(e) => setConsent(e.target.checked)} data-testid="model-transition-consent" />
            <span>I understand that my monthly plan will end on {when || 'the end of my paid period'} and that I will be billed pay-as-you-go after that.</span>
          </label>
          {request.isError && <p role="alert" className="text-sm text-danger">{errorText}</p>}
          <DialogFooter>
            <Button type="button" variant="outline" className="min-h-11" onClick={() => setOpen(false)}>Keep my monthly plan</Button>
            <Button type="button" className="min-h-11" disabled={!consent || request.isPending} onClick={() => request.mutate()} data-testid="model-transition-confirm">
              {request.isPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}Confirm the switch
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
