// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { describeTopUpError } from '../features/settings/components/AddMoneyDialog';
import { TOPUP_MAX_MINOR, walletBillingApi } from '../features/settings/api/walletBillingApi';
import { MAX_PRICE_PKR } from '../lib/limits';

afterEach(() => vi.unstubAllGlobals());

describe('Add Money errors', () => {
  it('shows the plain sentence from the standard error envelope, with no CODE prefix', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({
      ok: false,
      status: 422,
      statusText: 'Unprocessable',
      json: async () => ({ error: { code: 'WALLET_TOPUP_BELOW_MINIMUM', message: 'The smallest top-up is PKR 500.00.', request_id: 'r1' } }),
    }));

    const failure = await walletBillingApi
      .submitTopUp({ amountMinor: 100, paymentMethod: 'jazzcash', reference: 'REF-1234', idempotencyKey: 'k1', file: new File(['x'], 'p.png', { type: 'image/png' }) })
      .catch((e) => e);

    expect(describeTopUpError(failure)).toBe('The smallest top-up is PKR 500.00.');
    expect((failure as { code?: string }).code).toBe('WALLET_TOPUP_BELOW_MINIMUM');
  });

  it('drops an internal CODE prefix if an older server still sends one', () => {
    expect(describeTopUpError(new Error('WALLET_TOPUP_BELOW_MINIMUM: The smallest top-up is PKR 500.00.'))).toBe('The smallest top-up is PKR 500.00.');
  });

  it('falls back to a calm sentence for an unreadable error', () => {
    expect(describeTopUpError(null)).toMatch(/could not be submitted/);
  });
});

describe('limits mirrored from the server', () => {
  it('matches the server maximums', () => {
    expect(TOPUP_MAX_MINOR).toBe(100_000_000);
    expect(MAX_PRICE_PKR).toBe(10_000_000);
  });
});
