import { describe, expect, it } from 'vitest';
import { aiOrdersView, chargesOtherChannels, trialView } from '../lib/billingDisplay';
import type { BillingSummary } from '../features/settings/api/billingSummaryApi';

const channel = (key: string, label: string, charged: boolean, open: boolean) => ({ key, label, charged, open });

function summary(channels: ReturnType<typeof channel>[], over: Partial<BillingSummary['ai_orders']> = {}, trialState: 'active' | 'ended' = 'ended'): BillingSummary {
  return {
    billing_model: 'payg', timezone: 'Asia/Karachi', server_time: '2026-12-10T10:00:00+00:00',
    trial: { state: trialState, started_at: null, ends_at: '2026-12-04T14:00:00+00:00' },
    ai_orders: { new_orders_permitted: false, reason_code: 'PREPAID_TOP_UP_REQUIRED', top_up_resolves: true, ...over },
    commission: { channels, current: null, after_trial: null, this_month: {} },
  } as unknown as BillingSummary;
}

const whatsappOnly = [channel('whatsapp_ai', 'WhatsApp', true, false), channel('web', 'Web menu', false, true), channel('table_qr', 'Dine-in (table QR)', false, true)];
const allCharged = [channel('whatsapp_ai', 'WhatsApp', true, false), channel('web', 'Web menu', true, false), channel('table_qr', 'Dine-in (table QR)', true, false)];

describe('wallet and billing wording follows the charged channels', () => {
  it('keeps the WhatsApp wording when WhatsApp is the only charged channel', () => {
    const v = aiOrdersView(summary(whatsappOnly));
    expect(chargesOtherChannels(summary(whatsappOnly))).toBe(false);
    expect(v.title).toBe('New WhatsApp AI orders are paused');
    expect(v.rowLabel).toBe('WhatsApp AI orders');
    expect(v.statusText).toBe('Orders are paused');
    expect(trialView(summary(whatsappOnly), 0, Date.parse('2026-12-10T10:00:00Z')).detail).toContain('Completed WhatsApp AI orders');
  });

  it('lists every paused charged channel when others are charged too', () => {
    const v = aiOrdersView(summary(allCharged));
    expect(v.title).toBe('New orders on WhatsApp, Web menu and Dine-in are paused');
    expect(v.topUp).toBe(true);
    expect(v.rowLabel).toBe('Orders');
    expect(v.statusText).toBe('Orders are paused');
    expect(v.detail).not.toContain('AI orders');
  });

  it('names only the channels that are actually paused', () => {
    const some = [channel('whatsapp_ai', 'WhatsApp', true, true), channel('web', 'Web menu', true, false), channel('table_qr', 'Dine-in (table QR)', false, true)];
    expect(aiOrdersView(summary(some)).title).toBe('New orders on Web menu are paused');
  });

  it('the on state is channel-aware too', () => {
    const v = aiOrdersView(summary(allCharged.map((c) => ({ ...c, open: true })), { new_orders_permitted: true, reason_code: 'AI_ON', top_up_resolves: false }));
    expect(v.title).toBe('New orders are on');
    expect(v.statusText).toBe('Orders are on');
  });

  it('the trial-ended sentence does not say WhatsApp only when other channels are charged', () => {
    expect(trialView(summary(allCharged), 0, Date.parse('2026-12-10T10:00:00Z')).detail).toContain('orders on the charged channels');
  });
});
