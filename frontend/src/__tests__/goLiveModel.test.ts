import { describe, expect, it } from 'vitest';
import { buildGoLive } from '../features/dashboard/goLive';
import { pickStoreLink, storeShareMessage, whatsappShareUrl } from '../features/dashboard/storeLink';

const base = { menuItemCount: 0, whatsappConnected: false, orderCount: 0, tableCount: 0, dineInEnabled: true };

describe('get-live checklist model', () => {
  it('starts at 0 of 4 with the menu as the next step', () => {
    const s = buildGoLive(base);
    expect(s.total).toBe(4);
    expect(s.done).toBe(0);
    expect(s.next?.id).toBe('menu');
    expect(s.complete).toBe(false);
    expect(s.ready).toBe(true);
  });

  it('marks each step from real data and moves "next" along', () => {
    const s = buildGoLive({ ...base, menuItemCount: 12, whatsappConnected: true });
    expect(s.steps.filter((x) => x.done).map((x) => x.id)).toEqual(['menu', 'whatsapp']);
    expect(s.next?.id).toBe('order');
    expect(s.done).toBe(2);
  });

  it('is complete only when every step is done', () => {
    const s = buildGoLive({ menuItemCount: 3, whatsappConnected: true, orderCount: 1, tableCount: 2, dineInEnabled: true });
    expect(s.complete).toBe(true);
    expect(s.next).toBeNull();
  });

  it('leaves out the table step when dine-in is off or the tables are unknown', () => {
    expect(buildGoLive({ ...base, dineInEnabled: false }).steps.map((x) => x.id)).toEqual(['menu', 'whatsapp', 'order']);
    expect(buildGoLive({ ...base, tableCount: null }).steps.map((x) => x.id)).toEqual(['menu', 'whatsapp', 'order']);
  });

  it('is not ready while the menu or the orders are still unknown, so no wrong list is shown', () => {
    expect(buildGoLive({ ...base, menuItemCount: null }).ready).toBe(false);
    expect(buildGoLive({ ...base, orderCount: null }).ready).toBe(false);
  });

  it('every step points at a route inside the app', () => {
    expect(buildGoLive(base).steps.every((x) => x.to.startsWith('/') && x.cta.length > 0)).toBe(true);
  });
});

describe('store link helpers', () => {
  it('prefers the canonical address, falls back to the default, and rejects anything that is not a web address', () => {
    expect(pickStoreLink({ canonical_url: 'https://shop.example.pk/', default_url: 'https://x.orderpilot.pk' })).toBe('https://shop.example.pk');
    expect(pickStoreLink({ canonical_url: '', default_url: 'https://x.orderpilot.pk' })).toBe('https://x.orderpilot.pk');
    expect(pickStoreLink({ canonical_url: 'javascript:alert(1)', default_url: null })).toBeNull();
    expect(pickStoreLink(null)).toBeNull();
    expect(pickStoreLink({})).toBeNull();
  });

  it('builds a share message and a WhatsApp link that works without a phone number', () => {
    const message = storeShareMessage('Burger Barn', 'https://burger.orderpilot.pk');
    expect(message).toBe('Order from Burger Barn here: https://burger.orderpilot.pk');
    expect(storeShareMessage('  ', 'https://a.pk')).toBe('Order from us here: https://a.pk');
    const url = whatsappShareUrl(message);
    expect(url.startsWith('https://wa.me/?text=')).toBe(true);
    expect(decodeURIComponent(url.split('text=')[1])).toBe(message);
  });
});
