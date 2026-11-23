/**
 * Wording for the restaurant Analytics screen. Pure functions, so every claim on the screen is tested: a figure is shown only
 * when the server sent it, a rate only when it has something to divide by, and a comparison only when it is real.
 */

export type AnalyticsPreset = 'today' | 'yesterday' | '7days' | '30days' | 'thisMonth' | 'all' | string;

/** The period the figures cover, as a plain phrase ("today", "the last 7 days"). */
export function periodPhrase(preset: AnalyticsPreset): string {
  switch (preset) {
    case 'today': return 'today';
    case 'yesterday': return 'yesterday';
    case '7days': return 'the last 7 days';
    case '30days': return 'the last 30 days';
    case 'thisMonth': return 'this month';
    case 'all': return 'all time';
    default: return 'the selected dates';
  }
}

/** Heading form of the period ("Today", "Last 7 days"). */
export function periodTitle(preset: AnalyticsPreset): string {
  switch (preset) {
    case 'today': return 'Today';
    case 'yesterday': return 'Yesterday';
    case '7days': return 'Last 7 days';
    case '30days': return 'Last 30 days';
    case 'thisMonth': return 'This month';
    case 'all': return 'All time';
    default: return 'Selected dates';
  }
}

/** What the comparison is against. All time has nothing before it, so it never gets one. */
function previousPhrase(preset: AnalyticsPreset): string | null {
  switch (preset) {
    case 'today': return 'yesterday';
    case 'yesterday': return 'the day before';
    case '7days': return 'the previous 7 days';
    case '30days': return 'the previous 30 days';
    case 'thisMonth': return 'last month';
    case 'all': return null;
    default: return 'the previous period';
  }
}

/**
 * "12% more than the previous 7 days", only when the server sent a real, non-zero percentage for a period that has a previous
 * one. A missing value, a flat 0%, and "new activity" (the previous period was zero, so there is no percentage) say nothing.
 */
export function comparisonNote(
  changePct: number | null | undefined,
  state: string | undefined,
  preset: AnalyticsPreset,
  words: { up: string; down: string } = { up: 'more', down: 'fewer' },
): string | null {
  const previous = previousPhrase(preset);
  if (!previous) return null;
  if (state === 'new_activity' || state === 'zero_activity') return null;
  if (typeof changePct !== 'number' || !Number.isFinite(changePct) || changePct === 0) return null;
  return `${Math.abs(Math.round(changePct))}% ${changePct > 0 ? words.up : words.down} than ${previous}`;
}

/** Average order value, only when there is at least one settled order to average over. */
export function averageOrder(revenue: number | null | undefined, settledOrders: number | null | undefined): number | null {
  if (typeof revenue !== 'number' || typeof settledOrders !== 'number' || settledOrders <= 0) return null;
  return Math.round(revenue / settledOrders);
}

export interface AssistantShare {
  /** Chats the assistant answered on its own, as a percent of chats that got any reply. */
  assistant: number;
  /** Chats where staff replied, as a percent of chats that got any reply. */
  staff: number;
}

/**
 * Who answered WhatsApp chats. The server computes both percentages over the same base (chats that got a reply in the period)
 * and sends null when nothing was answered. Anything else (one value missing, values that do not add up to 100) is not shown,
 * so the screen never pairs "100% automation" with a figure that contradicts it.
 */
export function assistantShare(aiPct: number | null | undefined, humanPct: number | null | undefined): AssistantShare | null {
  if (typeof aiPct !== 'number' || typeof humanPct !== 'number') return null;
  if (!Number.isFinite(aiPct) || !Number.isFinite(humanPct)) return null;
  if (aiPct < 0 || humanPct < 0 || Math.round(aiPct + humanPct) !== 100) return null;
  return { assistant: Math.round(aiPct), staff: Math.round(humanPct) };
}

/** One plain sentence about the assistant's share, with how many chats it is based on. */
export function assistantSentence(share: AssistantShare | null, totalChats: number | null | undefined, preset: AnalyticsPreset): string {
  const chats = typeof totalChats === 'number' && totalChats > 0 ? totalChats : 0;
  if (!share) {
    return chats > 0
      ? `${chats} WhatsApp ${chats === 1 ? 'chat' : 'chats'} had messages ${periodPhrase(preset)}, but no reply was sent yet.`
      : `No WhatsApp chats ${periodPhrase(preset)}.`;
  }
  const base = chats > 0 ? ` Based on ${chats} ${chats === 1 ? 'chat' : 'chats'} with messages ${periodPhrase(preset)}.` : '';
  if (share.staff === 0) return `The assistant answered every chat that got a reply, with no staff help.${base}`;
  if (share.assistant === 0) return `Staff replied in every chat that got a reply.${base}`;
  return `The assistant answered ${share.assistant}% of chats on its own. Staff replied in ${share.staff}%.${base}`;
}

/** A small base is said out loud: a percentage of two chats is not a trend. */
export function smallSampleNote(totalChats: number | null | undefined): string | null {
  if (typeof totalChats !== 'number' || totalChats <= 0 || totalChats >= 10) return null;
  return 'Only a few chats so far, so this can change quickly.';
}
