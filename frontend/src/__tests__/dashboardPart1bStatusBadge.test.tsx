// @vitest-environment jsdom
import { describe, it, expect, afterEach } from 'vitest';
import { render, cleanup } from '@testing-library/react';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { OrderStatusBadge, PaymentStatusBadge, StatusBadge, humanizeStatus } from '../components/shared/StatusBadge';

afterEach(cleanup);

const tone = (el: HTMLElement) =>
  ['success', 'warning', 'danger'].find((t) => el.className.includes(`bg-${t}-soft`)) ?? (el.className.includes('bg-counter') ? 'neutral' : 'unknown');

describe('StatusBadge on the four badge tones', () => {
  it('maps order states to a meaningful tone with a sentence-case label', () => {
    const cases: Array<[string, string, string]> = [
      ['new', 'New order', 'warning'],
      ['confirmed', 'Confirmed', 'neutral'],
      ['preparing', 'In the kitchen', 'neutral'],
      ['ready', 'Ready', 'success'],
      ['completed', 'Completed', 'success'],
      ['cancelled', 'Cancelled', 'danger'],
    ];
    for (const [status, label, expected] of cases) {
      const { container } = render(<StatusBadge status={status} />);
      const badge = container.firstElementChild as HTMLElement;
      expect(badge.textContent).toBe(label);
      expect(tone(badge)).toBe(expected);
      cleanup();
    }
  });

  it('shows campaign and unknown statuses readably instead of the raw code', () => {
    const { container, rerender } = render(<StatusBadge status="sent" />);
    expect(container.textContent).toBe('Sent');
    rerender(<StatusBadge status="partially_delivered" />);
    expect(container.textContent).toBe('Partially delivered');
    expect(tone(container.firstElementChild as HTMLElement)).toBe('neutral');
    expect(humanizeStatus('')).toBe('');
  });

  it('keeps the fulfilment-aware and cash-on-delivery wording of the order and payment badges', () => {
    const { container, rerender } = render(<OrderStatusBadge status="completed" fulfillmentType="delivery" />);
    expect(container.textContent).toBe('Delivered');
    rerender(<OrderStatusBadge status="completed" fulfillmentType="pickup" />);
    expect(container.textContent).toBe('Collected');
    rerender(<PaymentStatusBadge status="pending" isCod />);
    expect(container.textContent).toBe('Unpaid, cash on delivery');
    rerender(<PaymentStatusBadge status="pending" isCod fulfillmentType="dine_in" />);
    expect(container.textContent).toBe('Unpaid, pay at the table');
    rerender(<PaymentStatusBadge status="verification_pending" />);
    expect(container.textContent).toBe('Payment to verify');
    expect(tone(container.firstElementChild as HTMLElement)).toBe('warning');
  });

  it('has no hard-coded palette colours, dots or pulsing', () => {
    const source = readFileSync(resolve(process.cwd(), 'src/components/shared/StatusBadge.tsx'), 'utf8');
    expect(source).not.toMatch(/#[0-9a-fA-F]{3,6}\b/);
    expect(source).not.toMatch(/\b(?:bg|text|border)-(?:blue|emerald|green|amber|red|rose|slate)-\d{2,3}\b/);
    expect(source).not.toContain('animate-pulse');
    expect(source).not.toContain('rounded-full');
  });
});
