<?php

namespace App\Support\Accounting;

use App\Support\Money\Money;

/**
 * Works out the tax on one amount. Taxes apply in the order given; a compound tax is charged
 * on the amount plus the taxes before it. All inclusive or all exclusive, never mixed.
 */
final class TaxCalculator
{
    /**
     * @param  list<array{code: string, kind: string, rate_bps: int, inclusive: bool, compound: bool}>  $taxes
     * @return array{net: Money, gross: Money, payable: Money, lines: list<array{code: string, kind: string, amount: Money}>}
     *                                                                                                                        gross is what is invoiced; payable is gross less any withholding.
     */
    public static function calculate(Money $amount, array $taxes): array
    {
        $inclusive = $taxes !== [] && $taxes[0]['inclusive'];
        foreach ($taxes as $tax) {
            if ($tax['inclusive'] !== $inclusive) {
                throw new \InvalidArgumentException('Inclusive and exclusive taxes cannot be mixed.');
            }
        }

        // Each tax as a fraction of the net amount. Withholding and reverse charge are not added to it.
        $factors = [];
        $added = '0';
        foreach ($taxes as $tax) {
            $rate = in_array($tax['kind'], ['exempt', 'zero'], true) ? '0' : bcdiv((string) $tax['rate_bps'], '10000', 10);
            $factor = $tax['compound'] ? bcmul(bcadd('1', $added, 10), $rate, 10) : $rate;
            $factors[] = $factor;
            if (! in_array($tax['kind'], ['withholding', 'reverse_charge'], true)) {
                $added = bcadd($added, $factor, 10);
            }
        }

        $net = $inclusive
            ? Money::ofMinor((int) bcround(bcdiv((string) $amount->amount, bcadd('1', $added, 10), 10), 0), $amount->currency)
            : $amount;

        $lines = [];
        $gross = $net;
        $withheld = Money::ofMinor(0, $amount->currency);
        foreach ($taxes as $i => $tax) {
            $value = $net->multiply($factors[$i]);
            $lines[] = ['code' => $tax['code'], 'kind' => $tax['kind'], 'amount' => $value];
            if ($tax['kind'] === 'withholding') {
                $withheld = $withheld->add($value);
            } elseif ($tax['kind'] !== 'reverse_charge') {
                $gross = $gross->add($value);
            }
        }
        // An inclusive price is what was agreed: any rounding difference belongs to the net.
        if ($inclusive) {
            $net = $net->add($amount->subtract($gross));
            $gross = $amount;
        }

        return ['net' => $net, 'gross' => $gross, 'payable' => $gross->subtract($withheld), 'lines' => $lines];
    }
}
