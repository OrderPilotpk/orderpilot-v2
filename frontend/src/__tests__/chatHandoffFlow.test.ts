import { describe, it, expect } from 'vitest';
import { IDLE_REMINDER_MINUTES, IDLE_RETURN_MINUTES, deriveAlerts, idleDismissKey, minutesQuiet, staffHasChat } from '../features/alerts/alertState';
import { buildHomeActions } from '../features/dashboard/homeModel';

/**
 * A chat has three states: waiting for a person (the assistant handed it over, nobody answered), with the team (they took it over and
 * are replying) and with the assistant. Only the first is an alert. A chat the team took over and then left quiet gets one reminder after
 * 15 minutes; the server gives it back to the assistant after 30.
 */
const NOW = Date.parse('2026-12-04T15:00:00Z');
const minutesAgo = (m: number) => new Date(NOW - m * 60_000).toISOString();
const taken = (quiet: number, extra: Record<string, unknown> = {}) => ({
  id: 'c1', customerName: 'kebad', handlingMode: 'human', isTakeoverActive: true, aiStatus: 'normal', humanLastActivityAt: minutesAgo(quiet), ...extra,
});

describe('chat hand-off flow: the three states', () => {
  it('1. the assistant handed the chat over and nobody answered: waiting alert', () => {
    const alerts = deriveAlerts([], [{ id: 'c1', customerName: 'kebad', handlingMode: 'human', isTakeoverActive: true, aiStatus: 'needs_attention' }], new Set(), NOW);

    expect(alerts).toHaveLength(1);
    expect(alerts[0]).toMatchObject({ kind: 'chat', reason: 'waiting', key: 'chat:c1' });
  });

  it('2. the team took it over and is replying: no alert at all', () => {
    expect(deriveAlerts([], [taken(0)], new Set(), NOW)).toHaveLength(0);
    expect(deriveAlerts([], [taken(14)], new Set(), NOW)).toHaveLength(0);
  });

  it('3. the assistant is answering (or paused): no alert', () => {
    expect(deriveAlerts([], [{ id: 'c1', handlingMode: 'ai', aiStatus: 'normal' }, { id: 'c2', handlingMode: 'ai_paused', aiStatus: 'normal' }], new Set(), NOW)).toHaveLength(0);
  });

  it('the moment the team takes over, the waiting alert is gone (the assistant problem flag is cleared by the server)', () => {
    const before = [{ id: 'c1', customerName: 'kebad', handlingMode: 'human', aiStatus: 'needs_attention' }];
    const after = [taken(0)];

    expect(deriveAlerts([], before, new Set(), NOW)).toHaveLength(1);
    expect(deriveAlerts([], after, new Set(), NOW)).toHaveLength(0);
  });
});

describe('chat hand-off flow: the reminder after 15 quiet minutes', () => {
  it('is not shown before 15 minutes and is shown from 15 on, with the minutes', () => {
    expect(deriveAlerts([], [taken(IDLE_REMINDER_MINUTES - 1)], new Set(), NOW)).toHaveLength(0);

    const alerts = deriveAlerts([], [taken(IDLE_REMINDER_MINUTES)], new Set(), NOW);
    expect(alerts).toHaveLength(1);
    expect(alerts[0]).toMatchObject({ kind: 'chat', reason: 'idle', key: 'chat-idle:c1', idleMinutes: IDLE_REMINDER_MINUTES });
  });

  it('a reply from the team resets it (the server moves humanLastActivityAt) and handing back removes it', () => {
    expect(deriveAlerts([], [taken(20)], new Set(), NOW)).toHaveLength(1);
    expect(deriveAlerts([], [taken(0)], new Set(), NOW)).toHaveLength(0);
    expect(deriveAlerts([], [{ id: 'c1', handlingMode: 'ai', aiStatus: 'normal', humanLastActivityAt: null }], new Set(), NOW)).toHaveLength(0);
  });

  it('a waiting chat never also gets a reminder, and a chat without a known time gets none', () => {
    expect(deriveAlerts([], [taken(40, { aiStatus: 'needs_attention' })], new Set(), NOW).map((a) => (a as any).reason)).toEqual(['waiting']);
    expect(deriveAlerts([], [taken(40, { humanLastActivityAt: null })], new Set(), NOW)).toHaveLength(0);
    expect(deriveAlerts([], [taken(40, { humanLastActivityAt: 'not a date' })], new Set(), NOW)).toHaveLength(0);
  });

  it('dismissing the waiting alert does not hide a later reminder, and dismissing the reminder does not hide a waiting alert', () => {
    expect(deriveAlerts([], [taken(20)], new Set(['c1']), NOW)).toHaveLength(1);
    expect(deriveAlerts([], [taken(20)], new Set([idleDismissKey('c1')]), NOW)).toHaveLength(0);
    expect(deriveAlerts([], [{ id: 'c1', aiStatus: 'needs_attention' }], new Set([idleDismissKey('c1')]), NOW)).toHaveLength(1);
  });

  it('the helpers agree: who has the chat and how long they have been quiet', () => {
    expect(staffHasChat(taken(1))).toBe(true);
    expect(staffHasChat({ id: 'c1', handlingMode: 'ai' })).toBe(false);
    expect(minutesQuiet(taken(17), NOW)).toBe(17);
    expect(minutesQuiet({ id: 'c1', handlingMode: 'ai' }, NOW)).toBeNull();
    expect(IDLE_RETURN_MINUTES).toBeGreaterThan(IDLE_REMINDER_MINUTES);
  });
});

describe('chat hand-off flow: the Home list', () => {
  it('lists a waiting chat as waiting, and a quiet chat as still with you, never both for the same chat', () => {
    const waiting = buildHomeActions([], [{ id: 'c1', customerName: 'kebad', aiStatus: 'needs_attention' }], true, NOW);
    expect(waiting.map((a) => a.id)).toEqual(['chats']);
    expect(waiting[0].label).toContain('waiting for a person');

    const quiet = buildHomeActions([], [taken(16)], true, NOW);
    expect(quiet.map((a) => a.id)).toEqual(['quiet-chats']);
    expect(quiet[0].label).toBe("kebad's chat is still with you");
    expect(quiet[0].detail).toContain(`${IDLE_RETURN_MINUTES} minutes`);
  });

  it('lists nothing while the team is replying (under 15 minutes) or after the chat was handed back', () => {
    expect(buildHomeActions([], [taken(3)], true, NOW)).toHaveLength(0);
    expect(buildHomeActions([], [{ id: 'c1', handlingMode: 'ai', aiStatus: 'normal' }], true, NOW)).toHaveLength(0);
  });

  it('says how many when several chats are still with the team', () => {
    const actions = buildHomeActions([], [taken(20), taken(30, { id: 'c2', customerName: 'Sara' })], true, NOW);

    expect(actions).toHaveLength(1);
    expect(actions[0].label).toBe('2 chats are still with you');
  });
});
