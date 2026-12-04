// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { customerReplied, deriveAlerts, replyAlertKey } from '../features/alerts/alertState';
import { showDesktopChatNotification } from '../features/alerts/OrderAlertCenter';
import { buildHomeActions } from '../features/dashboard/homeModel';

const NOW = Date.parse('2026-12-04T15:00:00Z');
const taken = (over: Record<string, unknown> = {}) => ({
  id: 'c1', customerName: 'Ali', handlingMode: 'human', aiStatus: 'normal', unreadCount: 0,
  humanLastActivityAt: '2026-12-04T14:59:00Z', lastMessageAt: '2026-12-04T14:59:30Z', ...over,
});
const chatAlerts = (convs: any[], dismissed: string[] = []) => deriveAlerts([], convs, new Set(dismissed), NOW).filter((a) => a.kind === 'chat') as any[];

describe('a customer replies in a chat the team took over', () => {
  it('alerts: the team has the chat and the customer wrote something unread', () => {
    const alerts = chatAlerts([taken({ unreadCount: 1 })]);

    expect(alerts).toHaveLength(1);
    expect(alerts[0].reason).toBe('reply');
    expect(alerts[0].customerName).toBe('Ali');
  });

  it('does not alert when the message has been read, or the assistant has the chat', () => {
    expect(chatAlerts([taken({ unreadCount: 0 })])).toEqual([]);
    expect(chatAlerts([taken({ unreadCount: 2, handlingMode: 'ai' })])).toEqual([]);
  });

  it('a reply beats the quiet reminder instead of showing both, and a waiting chat stays "waiting"', () => {
    const old = taken({ unreadCount: 1, humanLastActivityAt: '2026-12-04T14:00:00Z' });
    expect(chatAlerts([old]).map((a) => a.reason)).toEqual(['reply']);
    expect(chatAlerts([taken({ unreadCount: 1, aiStatus: 'needs_attention' })]).map((a) => a.reason)).toEqual(['waiting']);
  });

  it('dismissing one reply does not hide the next message', () => {
    const first = taken({ unreadCount: 1 });
    const second = taken({ unreadCount: 2, lastMessageAt: '2026-12-04T14:59:50Z' });

    expect(chatAlerts([first], [replyAlertKey(first)])).toEqual([]);
    expect(chatAlerts([second], [replyAlertKey(first)])).toHaveLength(1);
    expect(customerReplied(second)).toBe(true);
  });

  it('shows on the home list', () => {
    const actions = buildHomeActions([], [taken({ unreadCount: 1 })], true, NOW);

    expect(actions.map((a) => a.id)).toEqual(['chat-replies']);
  });
});

describe('desktop notification for a chat alert', () => {
  const alert = { key: 'chat-reply:c1:x', kind: 'chat', conversationId: 'c1', customerName: 'Ali', reason: 'reply' } as any;
  afterEach(() => { vi.unstubAllGlobals(); Object.defineProperty(document, 'hidden', { configurable: true, value: false }); });

  function stub(permission: string, hidden: boolean) {
    const ctor = vi.fn();
    (ctor as any).permission = permission;
    vi.stubGlobal('Notification', ctor);
    Object.defineProperty(document, 'hidden', { configurable: true, value: hidden });
    return ctor;
  }

  it('shows when permitted and the tab is in the background', () => {
    const ctor = stub('granted', true);

    expect(showDesktopChatNotification(alert)).toBe(true);
    expect(ctor).toHaveBeenCalledWith('OrderPilot', expect.objectContaining({ body: 'Ali replied in the chat you took over' }));
  });

  it('stays quiet when the tab is on screen or permission is not granted', () => {
    const ctor = stub('granted', false);
    expect(showDesktopChatNotification(alert)).toBe(false);
    const denied = stub('denied', true);
    expect(showDesktopChatNotification(alert)).toBe(false);
    expect(ctor).not.toHaveBeenCalled();
    expect(denied).not.toHaveBeenCalled();
  });
});
