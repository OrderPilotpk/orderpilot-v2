import { describe, expect, it } from 'vitest';
import { isValidTableIdentifier } from '../lib/tableIdentifier';

describe('table identifier contract', () => {
  it.each(['1', '12', 'A1', 'VIP-1', 'Rooftop_5'])('accepts %s', (value) => {
    expect(isValidTableIdentifier(value)).toBe(true);
  });

  it.each(['', 'Table 12', 'VIP&1', 'A?1', 'Desk#5', '../12', '<script>', 'A'.repeat(17)])(
    'rejects %s',
    (value) => {
      expect(isValidTableIdentifier(value)).toBe(false);
    },
  );
});
