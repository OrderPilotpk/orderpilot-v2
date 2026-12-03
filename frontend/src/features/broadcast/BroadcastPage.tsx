import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { broadcastsApi } from '../../api/broadcasts.api';
import { Button } from '../../components/ui/button';
import { StatusBadge } from '../../components/shared/StatusBadge';
import { cn } from '../../lib/utils';
import { useWorkspaceStore } from '../../store/workspace.store';
import { useInAppShell } from '../../components/layout/appShellContext';

type Audience = 'all' | 'active_30d' | 'inactive_60d' | 'vip';

const AUDIENCES: Array<{ id: Audience; label: string; help: string }> = [
  { id: 'all', label: 'Everyone', help: 'All customers who have messaged you' },
  { id: 'active_30d', label: 'Ordered in the last 30 days', help: 'Recent customers' },
  { id: 'inactive_60d', label: 'No order for 60 days', help: 'Customers you may win back' },
  { id: 'vip', label: 'VIP', help: 'Customers marked VIP' },
];

const AUDIENCE_LABEL: Record<string, string> = Object.fromEntries(AUDIENCES.map((a) => [a.id, a.label]));

/**
 * Broadcast composer. There is no working broadcast backend yet (the route is locked as "coming soon"), so this screen
 * never shows invented audience sizes or a fake "sent" confirmation: it lets the owner draft and preview only.
 */
export function BroadcastPage() {
  const inAppShell = useInAppShell();
  const currentWorkspace = useWorkspaceStore((s) => s.currentWorkspace);
  const { data: campaigns = [] } = useQuery({
    queryKey: ['broadcast-campaigns'],
    queryFn: broadcastsApi.getCampaigns,
  });

  const [campaignName, setCampaignName] = useState('');
  const [audience, setAudience] = useState<Audience>('all');
  const [message, setMessage] = useState('Salam {{customer_name}}, this weekend at {{business_name}}: ');

  const insertName = () => setMessage((prev) => `${prev}{{customer_name}}`);

  const previewMessage = message
    .replace(/\{\{customer_name\}\}/g, 'Bilawal')
    .replace(/\{\{business_name\}\}/g, currentWorkspace.name);

  const fieldClass =
    'w-full rounded-lg border border-line-strong bg-paper px-3 text-base text-ink placeholder:text-ink-subtle focus:border-accent focus:outline-none focus:ring-2 focus:ring-accent/30';

  return (
    <div className={inAppShell ? 'space-y-4' : 'space-y-6'}>
      {!inAppShell && (
        <header>
          <h1 className="text-2xl font-semibold text-ink">Broadcast</h1>
          <p className="mt-1 text-base text-ink-muted">Draft a WhatsApp message for many customers at once.</p>
        </header>
      )}

      <div role="status" className="rounded-xl border border-warning/40 bg-warning-soft p-4" data-testid="broadcast-unavailable">
        <p className="font-semibold text-ink">Sending broadcasts is not available yet</p>
        <p className="mt-0.5 text-sm text-ink-muted">You can write and preview a message here. Nothing is sent and nothing is charged.</p>
      </div>

      <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
        <form className="space-y-5 rounded-xl border border-line bg-paper p-5 lg:col-span-7" onSubmit={(e) => e.preventDefault()} aria-label="Broadcast draft">
          <div>
            <label htmlFor="broadcast-name" className="mb-1.5 block text-sm font-medium text-ink">Name for your records</label>
            <input
              id="broadcast-name"
              type="text"
              value={campaignName}
              onChange={(e) => setCampaignName(e.target.value)}
              className={cn(fieldClass, 'h-11')}
              placeholder="Weekend deal"
              aria-describedby="broadcast-name-help"
            />
            <p id="broadcast-name-help" className="mt-1 text-sm text-ink-muted">Customers do not see this name.</p>
          </div>

          <fieldset>
            <legend className="mb-1.5 text-sm font-medium text-ink">Who gets it</legend>
            <div className="divide-y divide-line rounded-lg border border-line">
              {AUDIENCES.map((aud) => (
                <label key={aud.id} className="flex min-h-[52px] cursor-pointer items-center gap-3 px-3 py-2 hover:bg-counter">
                  <input
                    type="radio"
                    name="broadcast-audience"
                    value={aud.id}
                    checked={audience === aud.id}
                    onChange={() => setAudience(aud.id)}
                    className="h-5 w-5 accent-accent"
                  />
                  <span>
                    <span className="block text-base text-ink">{aud.label}</span>
                    <span className="block text-sm text-ink-muted">{aud.help}</span>
                  </span>
                </label>
              ))}
            </div>
            <p className="mt-1 text-sm text-ink-muted">The number of recipients is shown once sending is available.</p>
          </fieldset>

          <div>
            <div className="mb-1.5 flex items-center justify-between gap-3">
              <label htmlFor="broadcast-message" className="text-sm font-medium text-ink">Message</label>
              <Button type="button" variant="outline" onClick={insertName} className="h-11 sm:h-10">
                Insert customer name
              </Button>
            </div>
            <textarea
              id="broadcast-message"
              rows={5}
              value={message}
              onChange={(e) => setMessage(e.target.value)}
              className={cn(fieldClass, 'resize-y py-2.5')}
            />
          </div>

          <div className="flex flex-col gap-2 border-t border-line pt-4 sm:flex-row sm:items-center sm:justify-between">
            <p className="text-sm text-ink-muted">Sending opens when broadcasts are available for your restaurant.</p>
            <Button type="submit" disabled className="h-11 shrink-0">
              Send broadcast
            </Button>
          </div>
        </form>

        <section className="rounded-xl border border-line bg-paper p-5 lg:col-span-5" aria-labelledby="broadcast-preview-title">
          <h2 id="broadcast-preview-title" className="text-base font-semibold text-ink">Preview</h2>
          <p className="mt-0.5 text-sm text-ink-muted">How a customer named Bilawal would see it.</p>
          <div className="mt-4 rounded-lg bg-counter p-4">
            <p className="text-sm font-medium text-ink-muted">{currentWorkspace.name}</p>
            <div className="mt-2 max-w-[85%] rounded-lg border border-line bg-paper px-3 py-2 text-base text-ink">
              <p className="whitespace-pre-line break-words" data-testid="broadcast-preview">{previewMessage || 'Your message appears here.'}</p>
            </div>
          </div>
        </section>
      </div>

      <section aria-labelledby="broadcast-history-title" className="space-y-2">
        <h2 id="broadcast-history-title" className="text-base font-semibold text-ink">Sent broadcasts</h2>
        {campaigns.length === 0 ? (
          <p className="rounded-xl border border-line bg-paper p-5 text-sm text-ink-muted" data-testid="broadcast-history-empty">
            No broadcasts sent yet.
          </p>
        ) : (
          <ul className="divide-y divide-line rounded-xl border border-line bg-paper">
            {campaigns.map((camp) => (
              <li key={camp.id} className="flex flex-wrap items-center justify-between gap-3 p-4">
                <div className="min-w-0">
                  <p className="truncate text-base font-medium text-ink">{camp.name}</p>
                  <p className="text-sm text-ink-muted">
                    {camp.sentAt} · {AUDIENCE_LABEL[camp.targetAudience] || camp.targetAudience} · {camp.recipientCount} recipients
                  </p>
                </div>
                <StatusBadge status={camp.status} />
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}
