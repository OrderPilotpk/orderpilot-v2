import { beforeEach, describe, expect, it } from 'vitest';
import { useNotificationStore } from '../store/notification.store';

const notice = (id: string, applies = true) => ({ id, title: `Title ${id}`, message: `Message ${id}`, occurred_at: '2026-12-06T10:00:00Z', applies });

describe('billing notices in the bell', () => {
  beforeEach(() => useNotificationStore.getState().resetStore());

  it('lists notices that still apply, unread, linking to Settings > Billing', () => {
    useNotificationStore.getState().syncBillingNotices([notice('a'), notice('b', false)]);

    const list = useNotificationStore.getState().notifications;
    expect(list).toHaveLength(1);
    expect(list[0]).toMatchObject({ type: 'billing', title: 'Title a', read: false, link: '/settings?tab=billing' });
    expect(useNotificationStore.getState().getUnreadCount()).toBe(1);
  });

  it('keeps a notice read after the next refresh', () => {
    const s = useNotificationStore.getState();
    s.syncBillingNotices([notice('a')]);
    s.markAsRead('notif-billing-a');
    s.syncBillingNotices([notice('a')]);

    expect(useNotificationStore.getState().getUnreadCount()).toBe(0);
  });

  it('does not bring a cleared notice back, but shows a new one', () => {
    const s = useNotificationStore.getState();
    s.syncBillingNotices([notice('a')]);
    s.clearAll();
    s.syncBillingNotices([notice('a'), notice('b')]);

    expect(useNotificationStore.getState().notifications.map((n) => n.id)).toEqual(['notif-billing-b']);
  });

  it('drops a notice the server no longer lists', () => {
    const s = useNotificationStore.getState();
    s.syncBillingNotices([notice('a')]);
    s.syncBillingNotices([]);

    expect(useNotificationStore.getState().notifications).toHaveLength(0);
  });
});
