import { Button } from '../../../components/ui/button';
import type { CommissionChannel, CommissionTerms } from '../api/billingSummaryApi';

/** Plain words for one channel, from the server's own flags. Never shows a raw code. */
export function channelStatusText(channel: CommissionChannel): string {
  if (!channel.charged) return `${channel.label}: free`;
  if (channel.open) return `${channel.label}: charged, open`;
  if (channel.reason === 'PRICING_UNAVAILABLE') return `${channel.label}: charged, paused until your commission rate can be read`;
  return `${channel.label}: charged, paused: add funds to take orders again`;
}

/**
 * Which channels carry a commission and on what the commission is calculated, as the server worded it, plus a per-channel status
 * list. Renders nothing for an older server response that does not carry the channel fields.
 */
export function CommissionChannelsInfo({ terms, channels, onAddFunds, afterTrial = false }: { terms: CommissionTerms | null; channels?: CommissionChannel[]; onAddFunds?: () => void; afterTrial?: boolean }) {
  const hasSentences = !!terms && (!!terms.channels_sentence || !!terms.discount_basis_sentence);
  if (!hasSentences && (!channels || channels.length === 0)) return null;
  const anyPaused = !!channels?.some((c) => c.charged && !c.open);
  return (
    <div className="space-y-2" data-testid="commission-channels-info">
      {terms?.channels_sentence && <p className="text-sm text-ink" data-testid="commission-channels-sentence">{terms.channels_sentence}</p>}
      {terms?.discount_basis_sentence && <p className="text-sm text-ink-muted" data-testid="commission-discount-basis">{terms.discount_basis_sentence}</p>}
      {afterTrial && channels && channels.length > 0 && <p className="text-sm font-medium text-ink-muted" data-testid="commission-channels-after-trial">After your trial:</p>}
      {channels && channels.length > 0 && (
        <ul className="space-y-1" aria-label={afterTrial ? 'Sales channels after your trial' : 'Sales channels'} data-testid="commission-channel-list">
          {channels.map((c) => (
            <li key={c.key} className="text-sm text-ink" data-testid={`commission-channel-${c.key}`}>
              {channelStatusText(c)}
            </li>
          ))}
        </ul>
      )}
      {anyPaused && onAddFunds && (
        <Button type="button" size="sm" variant="outline" onClick={onAddFunds} data-testid="commission-channels-add-funds">Add funds</Button>
      )}
    </div>
  );
}
