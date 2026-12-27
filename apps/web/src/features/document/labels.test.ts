import { expect, it } from 'vitest';
import { expiryState } from './labels';

it('treats a document as good through its expiry date', () => {
  const noon = new Date(2027, 0, 15, 12);

  expect(expiryState(null, noon)).toBe('none');
  expect(expiryState('2027-01-15', noon)).toBe('current');
  expect(expiryState('2027-01-14', noon)).toBe('expired');
});
