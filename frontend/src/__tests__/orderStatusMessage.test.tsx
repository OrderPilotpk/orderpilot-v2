// @vitest-environment jsdom
import { afterEach, describe, expect, it } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { orderStatusMessage, orderStatusWhatsAppUrl, toWhatsAppNumber } from '../features/orders/orderMessages';
import { SendStatusButton } from '../features/orders/OrderSheetParts';

const order = { orderNumber: 'OP-1042', customerName: 'Sara Khan', customerPhone: '0311 0139271', status: 'preparing', fulfillmentType: 'pickup' };

describe('toWhatsAppNumber', () => {
  it('turns Pakistani formats into the country-code form WhatsApp wants', () => {
    expect(toWhatsAppNumber('0311 0139271')).toBe('923110139271');
    expect(toWhatsAppNumber('+92 311 0139271')).toBe('923110139271');
    expect(toWhatsAppNumber('3110139271')).toBe('923110139271');
    expect(toWhatsAppNumber('923110139271')).toBe('923110139271');
  });

  it('gives null for nothing, or for something too short to be a number', () => {
    expect(toWhatsAppNumber('')).toBeNull();
    expect(toWhatsAppNumber(null)).toBeNull();
    expect(toWhatsAppNumber('12345')).toBeNull();
    expect(toWhatsAppNumber('abc')).toBeNull();
  });
});

describe('orderStatusMessage', () => {
  it('greets by first name and says where the order is', () => {
    expect(orderStatusMessage(order, 'Burger Barn')).toBe('Hi Sara, your order OP-1042 is being prepared. Thank you for choosing Burger Barn.');
  });

  it('wording follows the order type when the order is ready or finished', () => {
    expect(orderStatusMessage({ ...order, status: 'ready', fulfillmentType: 'pickup' }, '')).toBe('Hi Sara, your order OP-1042 is ready for pickup.');
    expect(orderStatusMessage({ ...order, status: 'ready', fulfillmentType: 'delivery' }, '')).toContain('on its way');
    expect(orderStatusMessage({ ...order, status: 'ready', fulfillmentType: 'dine_in' }, '')).toContain('your table');
    expect(orderStatusMessage({ ...order, status: 'completed', fulfillmentType: 'delivery' }, '')).toContain('has been delivered');
    expect(orderStatusMessage({ ...order, status: 'completed', fulfillmentType: 'pickup' }, '')).toContain('has been collected');
    expect(orderStatusMessage({ ...order, status: 'completed', fulfillmentType: 'dine_in' }, '')).toContain('has been served');
  });

  it('does not thank a customer whose order was cancelled, and says what to do next', () => {
    const text = orderStatusMessage({ ...order, status: 'cancelled' }, 'Burger Barn');
    expect(text).toContain('has been cancelled');
    expect(text).toContain('message us');
    expect(text).not.toContain('Thank you');
  });

  it('leaves the name out for a walk-in or an unnamed customer', () => {
    expect(orderStatusMessage({ ...order, customerName: 'Walk-in' }, '')).toMatch(/^Hi, your order/);
    expect(orderStatusMessage({ ...order, customerName: '' }, '')).toMatch(/^Hi, your order/);
  });

  it('never mentions a tracking link', () => {
    expect(orderStatusMessage(order, 'Burger Barn')).not.toMatch(/https?:/);
  });
});

describe('orderStatusWhatsAppUrl and the button', () => {
  afterEach(() => cleanup());

  it('builds a chat link with the message typed in', () => {
    const url = orderStatusWhatsAppUrl(order, 'Burger Barn') as string;
    expect(url.startsWith('https://wa.me/923110139271?text=')).toBe(true);
    expect(decodeURIComponent(url.split('text=')[1])).toBe(orderStatusMessage(order, 'Burger Barn'));
  });

  it('has no link without a usable number', () => {
    expect(orderStatusWhatsAppUrl({ ...order, customerPhone: '' }, 'X')).toBeNull();
  });

  it('shows a link that opens in a new tab, and says the owner presses send', () => {
    render(<SendStatusButton order={order as any} businessName="Burger Barn" />);
    const link = screen.getByRole('link', { name: /send sara khan an update on whatsapp/i }) as HTMLAnchorElement;
    expect(link.target).toBe('_blank');
    expect(link.rel).toContain('noopener');
    expect(screen.getByText(/you press send/i)).toBeTruthy();
  });

  it('renders nothing when the order has no phone number', () => {
    const { container } = render(<SendStatusButton order={{ ...order, customerPhone: '' } as any} businessName="Burger Barn" />);
    expect(container.innerHTML).toBe('');
  });
});
