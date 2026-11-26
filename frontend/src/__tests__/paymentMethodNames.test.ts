import { describe, expect, it } from 'vitest';
import type { Order } from '../types';
import { onlineMethodName, paymentMethodLabel } from '../features/orders/orderPresentation';
import { paymentBadgeFor } from '../features/orders/OrderBoardCard';

const order = (over: Partial<Order>) => ({ id: 'o1', paymentMethod: 'jazzcash', paymentStatus: 'pending', fulfillmentType: 'delivery', ...over }) as Order;

describe('payment method names', () => {
  it('uses the proper names through one helper', () => {
    expect(onlineMethodName('jazzcash')).toBe('JazzCash');
    expect(onlineMethodName('easypaisa')).toBe('EasyPaisa');
    expect(onlineMethodName('bank_transfer')).toBe('Bank transfer');
    expect(onlineMethodName('some_new_method')).toBe('Some new method');
    expect(onlineMethodName(undefined)).toBe('');
    expect(paymentMethodLabel(order({ paymentMethod: 'easypaisa' }))).toBe('EasyPaisa');
    expect(paymentMethodLabel(order({ paymentMethod: 'cod', fulfillmentType: 'pickup' }))).toBe('Pay at Pickup');
  });

  it('keeps the card badge wording', () => {
    expect(paymentBadgeFor(order({ paymentStatus: 'paid', paymentMethod: 'bank_transfer' })).label).toBe('Paid · Bank transfer');
    expect(paymentBadgeFor(order({ paymentStatus: 'pending', paymentMethod: 'jazzcash' })).label).toBe('JazzCash · pending');
  });
});
