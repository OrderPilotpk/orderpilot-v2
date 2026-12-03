import { describe, it, expect } from 'vitest';
import { deriveAlerts, loudestKind, needsStaff } from '../features/alerts/alertState';
import type { Order } from '../types';

function order(overrides: Partial<Order> = {}): Order {
  return {
    id: 'o1',
    orderNumber: '#OP-0001',
    customerId: 'c1',
    customerName: 'Ali',
    customerPhone: '+923001234567',
    deliveryAddress: 'Unit 7',
    area: 'Latifabad',
    status: 'new',
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 550, quantity: 1 }],
    subtotal: 550,
    deliveryFee: 0,
    discount: 0,
    total: 550,
    paymentMethod: 'cod',
    paymentStatus: 'pending',
    createdAt: new Date().toISOString(),
    updatedAt: new Date().toISOString(),
    source: 'whatsapp',
    ...overrides,
  } as Order;
}

describe('deriveAlerts: what needs the owner right now', () => {
  it('a new order is an alert for as long as it is new', () => {
    const alerts = deriveAlerts([order()], [], new Set());

    expect(alerts).toHaveLength(1);
    expect(alerts[0]).toMatchObject({ kind: 'order', key: 'order:o1' });
  });

  it('is derived from the current state, so a reload does not lose it and nothing is treated as old', () => {
    const waiting = order();
    const first = deriveAlerts([waiting], [], new Set());
    const afterReload = deriveAlerts([{ ...waiting }], [], new Set());

    expect(afterReload).toEqual(first);
  });

  it('an order the owner already handled is not an alert', () => {
    for (const status of ['confirmed', 'preparing', 'ready', 'completed', 'cancelled'] as const) {
      expect(deriveAlerts([order({ status })], [], new Set()), status).toHaveLength(0);
    }
  });

  it('an order still waiting for the customer receipt is silent', () => {
    expect(deriveAlerts([order({ paymentMethod: 'jazzcash', paymentStatus: 'awaiting_receipt' })], [], new Set())).toHaveLength(0);
  });

  it('a receipt waiting for verification is a payment alert, not a second order alert', () => {
    const alerts = deriveAlerts([order({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending' })], [], new Set());

    expect(alerts).toHaveLength(1);
    expect(alerts[0].kind).toBe('payment');
  });

  it('a cancelled order with a pending receipt does not ring', () => {
    expect(deriveAlerts([order({ status: 'cancelled', paymentStatus: 'verification_pending' })], [], new Set())).toHaveLength(0);
  });

  it('a customer needing staff is an alert until dismissed', () => {
    const conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'needs_attention' }, { id: 'c10', aiStatus: 'normal' }];

    const alerts = deriveAlerts([], conversations, new Set());
    expect(alerts).toHaveLength(1);
    expect(alerts[0]).toMatchObject({ kind: 'chat', conversationId: 'c9', customerName: 'Sara' });

    expect(deriveAlerts([], conversations, new Set(['c9']))).toHaveLength(0);
  });

  it('a chat is waiting for a person when the assistant handed it over or hit a problem, even if the assistant is paused on it', () => {
    for (const flag of [{ requiresHuman: true }, { aiStatus: 'needs_attention' }, { handlingMode: 'human', aiStatus: 'needs_attention' }]) {
      expect(needsStaff({ id: 'x', ...flag }), JSON.stringify(flag)).toBe(true);
    }
    expect(needsStaff({ id: 'x', mode: 'ai', aiStatus: 'normal' })).toBe(false);
    expect(needsStaff(null)).toBe(false);
  });

  it('a chat the team has already taken over is NOT waiting for a person (they are replying)', () => {
    for (const flag of [{ mode: 'human' }, { human_takeover: true }, { isTakeoverActive: true }, { handlingMode: 'human' }]) {
      expect(needsStaff({ id: 'x', aiStatus: 'normal', ...flag }), JSON.stringify(flag)).toBe(false);
      expect(deriveAlerts([], [{ id: 'x', aiStatus: 'normal', ...flag }], new Set())).toHaveLength(0);
    }
  });

  it('puts payments first, then orders, then chats, and the loudest sound follows', () => {
    const alerts = deriveAlerts(
      [order({ id: 'a' }), order({ id: 'b', paymentStatus: 'verification_pending' })],
      [{ id: 'c1', aiStatus: 'needs_attention' }],
      new Set()
    );

    expect(alerts.map((a) => a.kind)).toEqual(['payment', 'order', 'chat']);
    expect(loudestKind(alerts)).toBe('payment');
    expect(loudestKind(alerts.filter((a) => a.kind !== 'payment'))).toBe('order');
    expect(loudestKind(alerts.filter((a) => a.kind === 'chat'))).toBe('chat');
    expect(loudestKind([])).toBeNull();
  });
});
