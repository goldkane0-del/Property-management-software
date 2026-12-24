export type Money = { amount: number; currency: string };

/** A rate is a decimal string: floating point would lose precision. */
export type ExchangeRate = {
  base: string;
  quote: string;
  rate: string;
  date: string;
  source: string;
};

// Must match App\Support\Money\Currency. Browser defaults differ for a few currencies.
const zeroDecimals = 'BIF CLP DJF GNF ISK JPY KMF KRW PYG RWF UGX VND VUV XAF XOF XPF'.split(' ');
const threeDecimals = 'BHD IQD JOD KWD LYD OMR TND'.split(' ');

export function exponentOf(currency: string): number {
  if (zeroDecimals.includes(currency)) return 0;
  return threeDecimals.includes(currency) ? 3 : 2;
}

export function toDecimalString({ amount, currency }: Money): string {
  if (!Number.isSafeInteger(amount)) throw new RangeError('Amount is not a safe integer.');
  const exponent = exponentOf(currency);
  const digits = Math.abs(amount)
    .toString()
    .padStart(exponent + 1, '0');
  const sign = amount < 0 ? '-' : '';
  if (exponent === 0) return `${sign}${digits}`;
  return `${sign}${digits.slice(0, -exponent)}.${digits.slice(-exponent)}`;
}

export function formatMoney(money: Money, locale: string): string {
  const exponent = exponentOf(money.currency);
  return new Intl.NumberFormat(locale, {
    style: 'currency',
    currency: money.currency,
    minimumFractionDigits: exponent,
    maximumFractionDigits: exponent,
  }).format(toDecimalString(money) as Intl.StringNumericLiteral);
}
