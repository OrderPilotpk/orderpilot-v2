import { Button } from '../../../components/ui/button';
import type { CommissionChannel, CommissionTerms } from '../api/billingSummaryApi';

/** Plain words for one channel, from the server's own flags. Never shows a raw code. */
export function channelStatusText(channel: CommissionChannel): string {
  if (!channel.charged) return `${channel.label}: free`;
  if (channel.open) return `${channel.label}: charged`;
  if (channel.reason === 'PRICING_UNAVAILABLE') return `${channel.label}: charged, paused until your commission rate can be read`;
  return `${channel.label}: charged, paused: add funds to take orders again`;
}

/**
 * Which channels carry a commission, as a per-channel list from the server's own flags. The server's channels sentence is shown only
 * when there is no list (an older response), so the same fact is never said twice. What the rate is calculated on (including the
 * discount basis) is stated once, by the caller's "The rate applies ..." line. Renders nothing when there is nothing to say.
 */
export function CommissionChannelsInfo({ terms, channels, onAddFunds, afterTrial = false }: { terms: CommissionTerms | null; channels?: CommissionChannel[]; onAddFunds?: () => void; afterTrial?: boolean }) {
  const hasList = !!channels && channels.length > 0;
  if (!hasList && !terms?.channels_sentence) return null;
  const anyPaused = !!channels?.some((c) => c.charged && !c.open);
  return (
    <div className="space-y-2" data-testid="commission-channels-info">
      {/* Shown when there is no list (older response), or when nothing is charged: then the sentence is the clearest summary. */}
      {terms?.channels_sentence && (!hasList || channels!.every((c) => !c.charged)) && <p className="text-sm text-ink" data-testid="commission-channels-sentence">{terms.channels_sentence}</p>}
      {hasList && (
        <div className="space-y-1.5">
          <p className="text-sm font-medium text-ink-muted" data-testid={afterTrial ? 'commission-channels-after-trial' : 'commission-channels-heading'}>
            {afterTrial ? 'After your trial:' : 'Your sales channels:'}
          </p>
          <ul className="flex flex-wrap gap-2" aria-label={afterTrial ? 'Sales channels after your trial' : 'Sales channels'} data-testid="commission-channel-list">
            {channels!.map((c) => (
              <li
                key={c.key}
                className={`text-xs font-medium px-2.5 py-1 rounded-full border ${!c.charged ? 'bg-counter text-ink border-line' : c.open ? 'bg-accent-soft text-accent-strong border-accent/30' : 'bg-warning-soft text-warning border-warning/30'}`}
                data-testid={`commission-channel-${c.key}`}
              >
                {channelStatusText(c)}
              </li>
            ))}
          </ul>
        </div>
      )}
      {anyPaused && onAddFunds && (
        <Button type="button" size="sm" variant="outline" onClick={onAddFunds} data-testid="commission-channels-add-funds">Add funds</Button>
      )}
    </div>
  );
}
