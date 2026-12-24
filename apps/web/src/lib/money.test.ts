import { describe, expect, it } from 'vitest';
import { formatPlainDate } from './dates';
import { formatMoney, toDecimalString } from './money';

describe('money', () => {
  it.each([
    [1500, 'JPY', '1500'],
    [5, 'USD', '0.05'],
    [-1234, 'NGN', '-12.34'],
    [1005, 'KWD', '1.005'],
  ])('writes %i %s as %s', (amount, currency, expected) => {
    expect(toDecimalString({ amount, currency })).toBe(expected);
  });

  it('formats without floating point drift', () => {
    expect(formatMoney({ amount: 9007199254740991, currency: 'USD' }, 'en-US')).toBe(
      '$90,071,992,547,409.91',
    );
  });

  it('refuses amounts it cannot represent', () => {
    expect(() => toDecimalString({ amount: 2 ** 53, currency: 'USD' })).toThrow(RangeError);
  });
});

it('does not shift calendar dates', () => {
  expect(formatPlainDate('2027-01-31', 'en-GB')).toBe('31 Jan 2027');
});
